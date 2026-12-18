<?php

namespace App\Services\Media;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Jobs\GroupReviewedPhotos;
use App\Models\Media;
use App\Services\Events\EventPhotoVersions;
use App\Support\PerceptualHash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Versions of one photo shared by different uploaders (docs/event-photo-versions.md).
 *
 * A photo joins a version group once, when it is first shared with everyone
 * who can see its place: an approved photo in an Event, or an approved
 * Everyone + discoverable gallery photo for Explore. It is compared only with
 * other uploaders' photos already shared there, so a private, unreviewed or
 * unlisted copy is never compared with anyone else's. The group is a hint
 * stored on the row; listings rank and count only the versions the viewer can
 * see ({@see self::collapseExplore()}, {@see EventPhotoVersions::collapse()}),
 * so a version hidden from the viewer never changes their card.
 */
class PhotoVersionGroups
{
    /** The same bound as an uploader's own versions in an Event. */
    public const MAX_DISTANCE = 4;

    public const NEAR_CANDIDATE_LIMIT = 512;

    /** Uploaders named on one card when bylines are on. */
    public const UPLOADER_LIMIT = 10;

    private const MIME_TYPES = ['image/jpeg', 'image/png', 'image/heic', 'image/heif'];

    /**
     * Columns a partly loaded model must have for assign() to judge it. A
     * missing audience, discoverable flag or Event reads as not shared.
     */
    private const REQUIRED = ['id', 'ulid', 'user_id', 'type', 'purpose', 'mime_type', 'upload_status', 'moderation_status'];

    /** EventPhotoVersions computes mixed_owners from visible candidates only. */
    public function rankOrder(bool $event = false): string
    {
        $quality = 'CASE WHEN media.version_sha256 IS NULL THEN media.photo_pixel_area ELSE COALESCE(media.version_width * media.version_height, 0) END DESC, CASE WHEN media.version_sha256 IS NULL THEN media.photo_metadata_score ELSE 0 END DESC';
        if (! $event) {
            return 'media.version_inherited ASC, '.$quality.', media.id ASC';
        }

        // An inherited variant cannot take another uploader's card.
        // When all visible edits are one uploader's, compare their quality first.
        return 'media.version_cover DESC, CASE WHEN media.mixed_owners THEN media.version_inherited ELSE 0 END ASC, '
            .$quality.', CASE WHEN media.photo_colour_score >= 3 THEN 1 ELSE 0 END DESC, media.version_inherited ASC, media.id ASC';
    }

    /**
     * Submit bulk-writes ordinary drafts without model events. One dispatch
     * per owner covers every approved, newly shared photo in that call.
     *
     * @param  iterable<Media>  $items
     */
    public function queue(iterable $items, bool $reassigned = false): void
    {
        // Inline drivers would decode an entire pass on a web worker.
        // These installations keep using the scheduled sweep.
        if (in_array(config('queue.default'), ['sync', 'deferred', 'null'], true)) {
            return;
        }
        $owners = [];
        foreach ($items as $media) {
            if (($reassigned || $media->version_sha256 === null) && $media->reviewed_object_key !== null
                && $media->version_attempted_at === null && $this->shared($media)) {
                $owners[$media->user_id] = true;
            }
        }
        foreach (array_keys($owners) as $ownerId) {
            DB::afterCommit(static function () use ($ownerId): void {
                try {
                    GroupReviewedPhotos::dispatch($ownerId);
                } catch (\Throwable $error) {
                    // The scheduled sweep still sees every ungrouped photo.
                    report($error);
                }
            });
        }
    }

    /** @return Builder<Media> */
    private function pending(): Builder
    {
        return Media::query()->whereNull('version_group_ulid')->where('type', MediaType::Photo->value)
            ->whereIn('mime_type', self::MIME_TYPES)->whereNotNull('user_id')
            ->where('upload_status', 'ready')->where('moderation_status', ModerationStatus::Approved->value)
            ->where(fn (Builder $shared) => $shared->where(fn (Builder $event) => $event->where('purpose', MediaPurpose::Event->value)->whereNotNull('event_id'))
                ->orWhere(fn (Builder $explore) => $explore->where('purpose', MediaPurpose::Gallery->value)
                    ->where('audience', Audience::Everyone->value)->where('discoverable', true)))
            ->where(fn (Builder $ready) => $ready->whereNotNull('version_sha256')->orWhereNotNull('reviewed_object_key'))
            ->where(fn (Builder $retry) => $retry->whereNotNull('version_sha256')->orWhereNull('version_attempted_at')->orWhere('version_attempted_at', '<', now()->subHour()));
    }

    /** The scheduler and the fast path share the same visibility and retry gates. */
    public function processPending(int $limit, ?int $ownerId = null, ?float $deadline = null): int
    {
        $query = $this->pending()->when($ownerId !== null, fn ($q) => $q->where('user_id', $ownerId));
        $items = (clone $query)->orderBy('version_attempted_at')->orderBy('id')->limit($limit)->get();
        $reader = app(ReviewedPhotoFingerprint::class);
        $grouped = 0;
        $claimed = false;
        foreach ($items as $media) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
            if ($media->version_sha256 === null) {
                // Claim before reading storage so the cron and queue workers
                // cannot both measure the same key. A failed claim expires
                // through the ordinary one-hour retry window.
                if ((clone $query)->whereKey($media->id)->whereNull('version_sha256')
                    ->where('reviewed_object_key', $media->reviewed_object_key)->where('disk', $media->disk)
                    ->toBase()->update(['version_attempted_at' => now()]) !== 1) {
                    continue;
                }
                $claimed = true;
            }
            $grouped += (int) $reader->verify($media);
        }
        if ($ownerId !== null && ($claimed || $grouped > 0) && $query->exists()) {
            GroupReviewedPhotos::dispatch($ownerId);
        }

        return $grouped;
    }

    /**
     * Join a version group the first time the photo is shared with its place.
     * Only this row changes, and only while it has no group.
     */
    public function assign(Media $media): void
    {
        $attributes = $media->getAttributes();
        foreach (self::REQUIRED as $column) {
            if (! array_key_exists($column, $attributes)) {
                return;
            }
        }
        if (($attributes['version_group_ulid'] ?? null) !== null) {
            return;
        }
        if (empty($attributes['version_sha256'])) {
            if ($media->wasRecentlyCreated || $media->wasChanged(['disk', 'reviewed_object_key', 'upload_status', 'moderation_status', 'purpose', 'event_id', 'audience', 'discoverable', 'deleted_at'])) {
                $this->queue([$media]);
            }

            return;
        }
        if (! $this->shared($media)) {
            return;
        }
        $media->version_inherited = false;
        $key = $media->purpose === MediaPurpose::Event ? $this->eventKey($media) : $this->exploreKey($media);
        Media::query()->whereKey($media->id)->whereNull('version_group_ulid')->where('version_sha256', $media->version_sha256)->update(['version_group_ulid' => $key, 'version_inherited' => $media->version_inherited]);
        $media->version_group_ulid = $key;
        $media->syncOriginalAttributes(['version_group_ulid', 'version_inherited']);
    }

    /** Leave the group, then join again: an Event photo that became another of its uploader's versions. */
    public function reassign(Media $media): void
    {
        Media::query()->whereKey($media->id)->update(['version_group_ulid' => null]);
        $media->version_group_ulid = null;
        $media->syncOriginalAttributes(['version_group_ulid', 'version_inherited']);
        $this->assign($media);
    }

    private function shared(Media $media): bool
    {
        if ($media->type !== MediaType::Photo || ! in_array($media->mime_type, self::MIME_TYPES, true)
            || $media->upload_status !== 'ready' || $media->moderation_status !== ModerationStatus::Approved
            || $media->user_id === null || $media->trashed()) {
            return false;
        }

        return match ($media->purpose) {
            MediaPurpose::Event => $media->event_id !== null,
            MediaPurpose::Gallery => $media->audience === Audience::Everyone && $media->discoverable,
            default => false,
        };
    }

    /**
     * Other uploaders' photos already shared in the same place.
     *
     * @return Builder<Media>
     */
    private function pool(Media $media): Builder
    {
        $query = Media::query()->where('type', MediaType::Photo->value)->whereIn('mime_type', self::MIME_TYPES)
            ->where('upload_status', 'ready')->where('moderation_status', ModerationStatus::Approved->value)
            ->whereNotNull('version_sha256')->whereNotNull('version_group_ulid')->where('version_inherited', false)
            ->whereNotNull('user_id')->where('user_id', '!=', $media->user_id)->whereKeyNot($media->id);

        return $media->purpose === MediaPurpose::Event
            ? $query->where('purpose', MediaPurpose::Event->value)->where('event_id', $media->event_id)
            : $query->where('purpose', MediaPurpose::Gallery->value)->where('audience', Audience::Everyone->value)->where('discoverable', true);
    }

    /**
     * The same file, or a perceptual hash within MAX_DISTANCE bits at the same
     * aspect ratio. Dimensions are needed for a visual match: a copy cropped to
     * another shape is a different picture.
     *
     * @param  Builder<Media>  $pool
     */
    private function candidate(Builder $pool, Media $media): ?Media
    {
        $columns = ['id', 'ulid', 'user_id', 'photo_group_ulid', 'version_group_ulid'];
        if (is_string($media->version_sha256) && $media->version_sha256 !== '') {
            $same = (clone $pool)->where('version_sha256', $media->version_sha256)->orderBy('id')->first($columns);
            if ($same !== null) {
                return $same;
            }
        }
        $hash = EventPhotoVersions::normalizeHash($media->version_hash);
        $width = (int) $media->version_width;
        $height = (int) $media->version_height;
        if ($hash === null || $width < 1 || $height < 1) {
            return null;
        }
        // Base64 is case-sensitive; MariaDB's default collation is not. The
        // indexed exact lookup reaches photos older than the near-match window.
        $exact = (clone $pool)->where('version_hash', $hash)->whereRaw('HEX(version_hash) = ?', [strtoupper(bin2hex($hash))])
            ->where('version_width', '>', 0)->where('version_height', '>', 0)->whereRaw('version_width * ? = version_height * ?', [$height, $width])
            ->orderBy('id')->first($columns);
        if ($exact !== null) {
            return $exact;
        }
        $best = null;
        $distance = self::MAX_DISTANCE + 1;
        $recent = $pool->whereNotNull('version_hash')->orderByDesc('id')->limit(self::NEAR_CANDIDATE_LIMIT)
            ->get([...$columns, 'version_hash', 'version_width', 'version_height']);
        foreach ($recent as $possible) {
            $shape = [(int) $possible->version_width, (int) $possible->version_height];
            if ($shape[0] < 1 || $shape[1] < 1 || $shape[0] * $height !== $shape[1] * $width) {
                continue;
            }
            $normalized = EventPhotoVersions::normalizeHash($possible->version_hash);
            $bits = $normalized === null ? null : PerceptualHash::hammingDistance($hash, $normalized);
            if ($bits !== null && $bits <= self::MAX_DISTANCE
                && ($best === null || $bits < $distance || ($bits === $distance && $possible->id < $best->id))) {
                $best = $possible;
                $distance = $bits;
            }
        }

        return $best;
    }

    /**
     * An uploader's own versions in an Event ({@see EventPhotoVersions}) stay
     * together: the photo takes the group one of them already joined. Otherwise
     * it joins another uploader's matching photo, or starts a group named after
     * its own versions' root.
     */
    private function eventKey(Media $media): string
    {
        $match = $this->candidate($this->pool($media), $media);
        if ($match !== null) {
            return $match->version_group_ulid;
        }
        // Recolours and imports can follow their own verified original, but
        // may neither seed a cross-account match nor outrank a direct match.
        if ($media->photo_group_ulid !== null) {
            $root = Media::query()->where('event_id', $media->event_id)->where('user_id', $media->user_id)
                ->where('ulid', $media->photo_group_ulid)->where('moderation_status', ModerationStatus::Approved)
                ->whereNotNull('version_sha256')->value('version_group_ulid');
            if (is_string($root)) {
                $media->version_inherited = true;

                return $root;
            }
        }

        return $media->ulid;
    }

    private function exploreKey(Media $media): string
    {
        $match = $this->candidate($this->pool($media), $media);

        return $match === null ? $media->ulid : ($match->version_group_ulid ?? $match->ulid);
    }

    private function exploreGroupSql(): string
    {
        $mimeTypes = "'".implode("','", self::MIME_TYPES)."'";

        return "CASE WHEN media.type = 'photo' AND media.mime_type IN (".$mimeTypes.') THEN COALESCE(media.version_group_ulid, media.ulid) ELSE media.ulid END';
    }

    /**
     * One card per version group among the rows the query already allows,
     * before pagination: the best version the viewer can see.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function collapseExplore(Builder $query): Builder
    {
        $ranked = (clone $query)->reorder()->setEagerLoads([])->select('media.id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY (media.version_group_ulid IS NULL), '.$this->exploreGroupSql().' ORDER BY '.$this->rankOrder().') AS version_rank');
        $ids = DB::query()->fromSub($ranked->toBase(), 'ranked_versions')->select('id')->where('version_rank', 1);

        return Media::query()->whereIn('media.id', $ids)->setEagerLoads($query->getEagerLoads());
    }

    /**
     * For each card with more than one version the viewer can see: how many,
     * and the ids of the best UPLOADER_LIMIT of them, best first. $visible is
     * the same query the cards were collapsed from.
     *
     * @param  Builder<Media>  $visible
     * @param  Collection<int, Media>  $cards
     * @return array<int, array{count: int, ids: list<int>}>
     */
    public function exploreVersions(Builder $visible, Collection $cards): array
    {
        $keys = [];
        foreach ($cards as $card) {
            if ($card->version_group_ulid !== null && $card->type === MediaType::Photo && in_array($card->mime_type, self::MIME_TYPES, true)) {
                $keys[$card->id] = $card->version_group_ulid ?? $card->ulid;
            }
        }
        if ($keys === []) {
            return [];
        }
        $group = $this->exploreGroupSql();
        $values = array_values(array_unique($keys));
        $ranked = (clone $visible)->reorder()->setEagerLoads([])
            ->where('media.type', MediaType::Photo->value)->whereIn('media.mime_type', self::MIME_TYPES)
            ->whereIn('media.version_group_ulid', $values)
            ->select('media.id')->selectRaw($group.' AS version_key')
            ->selectRaw('COUNT(*) OVER (PARTITION BY '.$group.') AS version_count')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY '.$group.' ORDER BY '.$this->rankOrder().') AS version_rank');
        $rows = DB::query()->fromSub($ranked->toBase(), 'visible_versions')
            ->where('version_rank', '<=', self::UPLOADER_LIMIT)->orderBy('version_rank')->get()->groupBy('version_key');
        $result = [];
        foreach ($keys as $id => $key) {
            $group = $rows->get($key);
            $count = $group === null ? 0 : (int) $group->first()->version_count;
            if ($count > 1) {
                $result[$id] = ['count' => $count, 'ids' => $group->map(fn (object $row): int => (int) $row->id)->values()->all()];
            }
        }

        return $result;
    }
}
