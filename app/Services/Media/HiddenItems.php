<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\MediaHide;
use App\Models\User;
use App\Services\Events\EventPhotoVersions;
use App\Services\Moderation\RestrictionGate;
use App\Support\HideGraph;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Hide, Unhide and the Hidden items list (docs/media/hidden-items.md). The
 * rules for what a hide covers live in {@see HideGraph}.
 */
class HiddenItems
{
    public const PAGE_SIZE = 24;

    /** Rows one Hide writes. The photo's group covers any version past it. */
    private const MAX_VERSIONS = 200;

    public function __construct(
        private readonly EventPhotoVersions $eventVersions,
        private readonly RestrictionGate $restrictions,
    ) {}

    /**
     * Other people's published uploads this viewer can open right now. Hiding
     * and the Hidden items list both start here, so the list never shows an
     * item, its uploader or its Event after access to it is gone. The hide
     * itself is kept, and applies again if access returns.
     *
     * @return Builder<Media>
     */
    public function visible(User $viewer): Builder
    {
        $query = Media::query()
            ->whereIn('media.purpose', [MediaPurpose::Gallery->value, MediaPurpose::Event->value])
            ->where('media.upload_status', 'ready')
            ->where('media.moderation_status', ModerationStatus::Approved->value)
            ->where('media.user_id', '!=', $viewer->id)
            ->viewableBy($viewer)
            ->whereHas('user', fn (Builder $owner) => $owner->active())
            // A deleted persona's media must not fall back to its owner's name.
            ->where(fn (Builder $identity) => $identity->whereNull('media.character_id')->orWhereHas('character'));
        if ($this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * Hide one version, or the whole photo with every version this viewer can
     * see now or later. Each version gets its own row, so one that is taken
     * out of the group afterwards stays hidden.
     */
    public function hide(User $viewer, Media $media, bool $wholePhoto): MediaHide
    {
        $ids = $wholePhoto
            ? $this->versionsOf($media, $this->visible($viewer))->orderBy('media.id')->limit(self::MAX_VERSIONS)->pluck('media.id')->all()
            : [];
        // The version the viewer was looking at comes first: it is the one Hidden items shows.
        $ids = array_values(array_unique([$media->id, ...$ids]));

        return DB::transaction(function () use ($viewer, $media, $wholePhoto, $ids): MediaHide {
            $anchor = fn (): Builder => MediaHide::query()->where('user_id', $viewer->id)->where('media_id', $media->id);
            $existing = $anchor()->lockForUpdate()->first();
            if ($existing instanceof MediaHide && ($existing->whole_photo || ! $wholePhoto)) {
                return $existing;
            }
            $set = (string) Str::ulid();
            // Versions hidden on their own before keep their own entry, so
            // undoing this leaves them hidden.
            MediaHide::query()->insertOrIgnore(array_map(fn (int $id): array => [
                'set_ulid' => $set, 'user_id' => $viewer->id, 'media_id' => $id,
                'whole_photo' => $wholePhoto, 'created_at' => now(), 'updated_at' => now(),
            ], $ids));
            $hide = MediaHide::query()->where('user_id', $viewer->id)->where('set_ulid', $set)->orderBy('id')->first();
            if ($hide === null) {
                // Every version had an entry already: this one now stands for the photo.
                $hide = $anchor()->firstOrFail();
                $hide->update(['whole_photo' => true]);
            }

            return $hide;
        });
    }

    /**
     * Hide every photo and video of a selection, each as its own Hide, so
     * Hidden items can bring one back on its own. A selected card stands for
     * the whole photo. The viewer's own uploads, and what they can no longer
     * open, are left out.
     *
     * @param  list<string>  $ulids
     * @return list<MediaHide> one per item hidden
     */
    public function hideSelection(User $viewer, array $ulids): array
    {
        $selected = $this->visible($viewer)->whereIn('media.ulid', $ulids)->orderBy('media.id')->get();

        return DB::transaction(fn (): array => array_values($selected
            ->map(fn (Media $media): MediaHide => $this->hide($viewer, $media, wholePhoto: true))->all()), attempts: 3);
    }

    /**
     * Undo every Hide a selection made.
     *
     * @param  list<string>  $setUlids
     */
    public function unhideSelection(User $viewer, array $setUlids): void
    {
        MediaHide::query()->where('user_id', $viewer->id)->whereIn('set_ulid', $setUlids)->delete();
    }

    /**
     * Undo one Hide.
     *
     * @return MediaHide|null another hide that still covers the item it stood for
     */
    public function unhide(User $viewer, string $setUlid): ?MediaHide
    {
        $set = MediaHide::query()->where('user_id', $viewer->id)->where('set_ulid', $setUlid);
        $media = (clone $set)->orderBy('id')->first()?->media;
        $set->delete();

        return $media instanceof Media ? $this->covering($viewer, $media) : null;
    }

    /** The viewer's hide that covers this item, or null when it is not hidden. */
    public function covering(User $viewer, Media $media): ?MediaHide
    {
        if ($media->user_id === $viewer->id) {
            return null;
        }
        $own = MediaHide::query()->where('user_id', $viewer->id)->where('media_id', $media->id)->first();
        if ($own instanceof MediaHide) {
            return $own;
        }
        $whole = HideGraph::wholePhotosCovering($media, $viewer->id)->first();

        return $whole === null ? null : (new MediaHide)->newFromBuilder($whole);
    }

    /**
     * What an item's own page says about a hide.
     *
     * @return array{ulid: string, whole_photo: bool}|null
     */
    public function state(User $viewer, Media $media): ?array
    {
        $hide = $this->covering($viewer, $media);

        return $hide === null ? null : $this->presentState($hide);
    }

    /** @return array{ulid: string, whole_photo: bool} */
    public function presentState(MediaHide $hide): array
    {
        return ['ulid' => $hide->set_ulid, 'whole_photo' => $hide->whole_photo];
    }

    /** The best version of an Event photo the viewer has not hidden, if any other is left. */
    public function remainingVersion(User $viewer, Media $media): ?string
    {
        if (! $this->isEventPhoto($media)) {
            return null;
        }
        $rest = HideGraph::excludeHidden($this->eventVersions->inGroup($this->eventVersions->visiblePhotos($viewer), $media), $viewer->id)
            ->where('media.id', '!=', $media->id);

        return $this->eventVersions->preferredOrder($rest)->value('media.ulid');
    }

    /** How many versions of this Event photo the viewer has hidden. */
    public function hiddenVersions(User $viewer, Media $media): int
    {
        return $this->isEventPhoto($media)
            ? HideGraph::onlyHidden($this->eventVersions->inGroup($this->eventVersions->visiblePhotos($viewer), $media), $viewer->id)->count()
            : 0;
    }

    public function count(User $viewer): int
    {
        return $this->listed($viewer)->distinct()->count('set_ulid');
    }

    /**
     * One entry per Hide, newest first.
     *
     * @return LengthAwarePaginator<int, array{ulid: string, whole_photo: bool, versions: int, hidden_at: ?string, media: Media}>
     */
    public function page(User $viewer): LengthAwarePaginator
    {
        $page = $this->listed($viewer)->toBase()->groupBy('set_ulid')
            ->selectRaw('set_ulid, MIN(id) AS first_id, COUNT(*) AS versions')
            ->orderByDesc('first_id')->paginate(self::PAGE_SIZE);
        $hides = MediaHide::query()->whereKey($page->getCollection()->pluck('first_id')->all())
            ->with(['media.event', 'media.user', 'media.character'])->get()->keyBy('id');

        return $page->through(function (object $row) use ($hides): array {
            $hide = $hides[$row->first_id];

            return $this->presentState($hide) + [
                'versions' => (int) $row->versions,
                'hidden_at' => $hide->created_at?->toIso8601String(),
                'media' => $hide->media,
            ];
        });
    }

    /** @return Builder<MediaHide> */
    private function listed(User $viewer): Builder
    {
        return MediaHide::query()->where('media_hides.user_id', $viewer->id)
            ->whereIn('media_hides.media_id', $this->visible($viewer)->select('media.id'));
    }

    private function isEventPhoto(Media $media): bool
    {
        return $media->purpose === MediaPurpose::Event && $media->type === MediaType::Photo
            && EventPhotoVersions::supportsMime($media->mime_type);
    }

    /**
     * @param  Builder<Media>  $visible
     * @return Builder<Media>
     */
    private function versionsOf(Media $media, Builder $visible): Builder
    {
        if ($this->isEventPhoto($media)) {
            return $this->eventVersions->inGroup($visible->where('media.type', MediaType::Photo->value), $media);
        }
        if ($media->isGalleryMedia() && $media->type === MediaType::Photo && $media->version_group_ulid !== null) {
            return $visible->where('media.purpose', MediaPurpose::Gallery->value)->where('media.version_group_ulid', $media->version_group_ulid);
        }

        return $visible->whereKey($media->id);
    }
}
