<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeKind;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\FileStorageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Photos that arrived without a copy they should have, for Admin → Media
 * processing (docs/media/media-processing.md). Photos are converted by the
 * browser that uploads them, so there is no queue: this lists what is missing
 * by the database alone, and MediaDerivativeScanner looks in storage too.
 */
class PhotoCopies
{
    public const PAGE = 50;

    private const CHECKED_KEY = 'media:photo-copies-checked-at';

    public function __construct(
        private readonly FileStorageService $storage,
        private readonly PdqImageService $pdq,
        private readonly VideoWorkerRecords $records,
        private readonly VideoQueue $videos,
    ) {}

    /** Photos nobody can view: browsers can't show a HEIC file, and its copy is missing. */
    public function unviewable(): int
    {
        return $this->photos()->where(fn (Builder $photo) => $this->heicWithoutCopy($photo))->count();
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $checkedAt = Cache::get(self::CHECKED_KEY);

        return [
            'needs_you' => $this->unviewable(),
            'missing' => $this->missing()->count(),
            'checked_at' => is_string($checkedAt) ? $checkedAt : null,
            'duplicates' => $this->duplicateCheck(),
        ];
    }

    /**
     * Photos missing a copy, oldest first, after an id.
     *
     * @return array{items: list<array<string, mixed>>, next_cursor: ?int}
     */
    public function page(?int $after): array
    {
        $rows = $this->missing()->with(['user:id,name', 'event:id,name'])
            ->when($after !== null, fn (Builder $rows) => $rows->where('id', '>', $after))
            ->orderBy('id')->limit(self::PAGE)->get();

        return [
            'items' => $rows->map(fn (Media $photo): array => [
                ...$this->item($photo),
                'missing' => array_values(array_map(
                    static fn (MediaDerivativeKind $kind): string => $kind->value,
                    array_filter([MediaDerivativeKind::Display, MediaDerivativeKind::Thumbnail], static fn (MediaDerivativeKind $kind): bool => $kind->expects($photo)
                        && $photo->getAttribute($kind->workingColumn()) === null && $photo->getAttribute($kind->reviewedColumn()) === null),
                )),
            ])->all(),
            'next_cursor' => $rows->count() === self::PAGE ? (int) $rows->last()?->id : null,
        ];
    }

    /**
     * What a row shows of the photo; nothing that identifies the content of a
     * private chat.
     *
     * @return array<string, mixed>
     */
    public function item(Media $photo): array
    {
        $private = $photo->purpose === MediaPurpose::Chat;
        $thumbnail = $private ? null : $photo->playbackThumbnailKey();

        return [
            'id' => $photo->id,
            'private' => $private,
            'name' => $private ? null : ($photo->title ?: $photo->original_filename),
            'url' => $private ? null : '/m/'.$photo->ulid,
            'uploader' => $photo->user?->name,
            'event' => $private ? null : $photo->event?->name,
            'thumbnail_url' => $thumbnail === null ? null : $this->storage->getSignedViewUrl(
                (string) config('media.thumbnail_disk'), $thumbnail, (int) config('media.view_url_ttl', 60), 'image/jpeg', stable: true,
            ),
            'heic' => $photo->requiresPhotoPreview(),
            'size_bytes' => $photo->size_bytes,
        ];
    }

    /** Storage was looked through to the end. */
    public function recordCheck(): void
    {
        Cache::forever(self::CHECKED_KEY, now()->toIso8601String());
    }

    /**
     * New photos whose PDQ hash the image worker has not made yet. They can be
     * viewed meanwhile. Null when this site has no image worker.
     *
     * @return array{waiting: int, oldest_at: ?string, worker: array{state: string, seen_at: ?string}}|null
     */
    private function duplicateCheck(): ?array
    {
        if (! $this->pdq->diskConfigured()) {
            return null;
        }
        $waiting = $this->photos()->whereNull('pdq_hash');
        $oldest = (clone $waiting)->min('created_at');

        return [
            'waiting' => $waiting->count(),
            'oldest_at' => $oldest === null ? null : Carbon::parse($oldest)->toIso8601String(),
            'worker' => $this->videos->worker($this->records->read()['image_worker']),
        ];
    }

    /** @return Builder<Media> */
    private function photos(): Builder
    {
        return Media::query()->where('type', MediaType::Photo->value)->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value);
    }

    /**
     * The database form of MediaDerivativeKind::expects() for a copy that is
     * recorded nowhere.
     *
     * @return Builder<Media>
     */
    private function missing(): Builder
    {
        return $this->photos()->where(fn (Builder $rows) => $rows
            ->where(fn (Builder $photo) => $photo->whereNull('thumbnail_key')->whereNull('reviewed_thumbnail_key'))
            ->orWhere(fn (Builder $photo) => $this->heicWithoutCopy($photo))
            ->orWhere(fn (Builder $photo) => $photo->whereNull('display_key')->whereNull('reviewed_display_key')
                ->whereRaw("LOWER(mime_type) <> 'image/gif'")
                ->where(fn (Builder $large) => $large->where('size_bytes', '>=', MediaDerivativeKind::DISPLAY_SKIP_BELOW_BYTES)
                    ->orWhere('photo_width', '>', MediaDerivativeKind::DISPLAY_MAX_EDGE)
                    ->orWhere('photo_height', '>', MediaDerivativeKind::DISPLAY_MAX_EDGE))));
    }

    /**
     * @param  Builder<Media>  $photo
     * @return Builder<Media>
     */
    private function heicWithoutCopy(Builder $photo): Builder
    {
        return $photo->whereNull('display_key')->whereNull('reviewed_display_key')
            ->whereRaw("LOWER(mime_type) IN ('image/heic', 'image/heif')");
    }
}
