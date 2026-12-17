<?php

namespace App\Services\Events;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\PhotoVersionGroups;
use App\Services\Moderation\RestrictionGate;
use App\Support\PerceptualHash;
use App\Support\RecolourMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Likely visual versions only: no original, metadata or Saved reference is
 * replaced. An uploader's own versions group at completion; versions from
 * different attendees group when approved ({@see PhotoVersionGroups}).
 */
class EventPhotoVersions
{
    public const NEAR_CANDIDATE_LIMIT = 512;

    private const MAX_DISTANCE = 4;

    /** Photos sharing one capture second: a burst rarely has more. */
    private const RECOLOUR_CANDIDATE_LIMIT = 8;

    /** The most of one thumbnail read for a recolour comparison. */
    private const RECOLOUR_THUMBNAIL_MAX_BYTES = 2 * 1024 * 1024;

    private const MIME_TYPES = ['image/jpeg', 'image/png', 'image/heic', 'image/heif'];

    /** {@see self::groupKey()} in SQL. */
    private const OWNER_SQL = 'CASE WHEN media.version_group_ulid IS NULL THEN media.user_id ELSE 0 END';

    private const GROUP_SQL = 'COALESCE(media.version_group_ulid, media.photo_group_ulid, media.ulid)';

    public static function supportsMime(string $mime): bool
    {
        return in_array($mime, self::MIME_TYPES, true);
    }

    public static function normalizeHash(?string $hash): ?string
    {
        $bytes = $hash === null ? false : base64_decode($hash, true);

        return $bytes !== false && strlen($bytes) === 32 ? base64_encode($bytes) : null;
    }

    /** @param array<string, mixed>|null $metadata @return array<string, mixed> */
    public static function metadataAttributes(?array $metadata): array
    {
        if ($metadata === null) {
            return [];
        }
        $width = isset($metadata['width'], $metadata['height']) ? (int) $metadata['width'] : null;
        $height = $width === null ? null : (int) $metadata['height'];
        $flags = [
            'has_gps' => (bool) ($metadata['has_gps'] ?? false),
            'has_capture_time' => (bool) ($metadata['has_capture_time'] ?? false),
            'has_camera' => (bool) ($metadata['has_camera'] ?? false),
        ];

        return [
            'photo_width' => $width, 'photo_height' => $height,
            'photo_pixel_area' => $width === null ? 0 : $width * $height,
            'photo_metadata' => array_intersect(array_keys($metadata), array_keys($flags)) === [] ? null : $flags,
            'photo_metadata_score' => ($flags['has_gps'] ? 4 : 0) + ($flags['has_capture_time'] ? 2 : 0) + ($flags['has_camera'] ? 1 : 0),
        ];
    }

    /** Resolve a named import target both before upload and under the completion lock. */
    public function namedOriginal(int $userId, ?int $eventId, string $original): Media
    {
        $matches = $eventId !== null ? Media::query()->where('event_id', $eventId)->where('user_id', $userId)
            ->where('purpose', MediaPurpose::Event)->where('type', MediaType::Photo)
            ->where('original_filename', $original)->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected)
            ->orderBy('id')->get(['id', 'ulid', 'photo_group_ulid', 'original_filename']) : collect();
        if ($matches->isEmpty()) {
            throw new \RuntimeException("no photo named {$original} is in the Event to add this version to; import it first");
        }
        if ($matches->map(fn (Media $photo): string => $photo->photo_group_ulid ?? $photo->ulid)->unique()->count() > 1) {
            throw new \RuntimeException("more than one photo named {$original} is in the Event; add this version in the app");
        }

        return $matches->first();
    }

    /**
     * Called while account, Event and the newly completed media row are
     * locked. $recolouredId is recolouredCandidateId()'s answer from before
     * the lock; here it is only checked to still be an eligible photo, so no
     * thumbnail is read while the Event is locked.
     */
    public function groupCompletedPhoto(Media $media, ?int $recolouredId = null): void
    {
        $hash = self::normalizeHash($media->perceptual_hash);
        if (! $this->groupable($media, $hash) || ! $media->isReady()) {
            return;
        }
        $query = $this->candidates($media);
        $candidate = $this->hashCandidate($query, (string) $hash);
        if ($candidate === null && $recolouredId !== null && $media->thumbnail_key !== null) {
            $candidate = (clone $query)->whereKey($recolouredId)->first(['id', 'ulid', 'photo_group_ulid']);
        }
        if ($candidate !== null) {
            // An unmatched root keeps NULL and implicitly owns its ULID. Only
            // the new locked row changes; older media locks and Saves stay intact.
            $media->photo_group_ulid = $candidate->photo_group_ulid ?? $candidate->ulid;
            $media->saveQuietly();
            // An approved photo joined a version group on approval; it now
            // follows its own versions instead.
            app(PhotoVersionGroups::class)->reassign($media);
        }
    }

    /**
     * Before an upload's completion transaction, without locks: the photo this
     * one is a recolour of, or that is a recolour of it ({@see RecolourMatch}).
     * Only when no hash would group it. Candidates were shot at the same second
     * and have the same dimensions, so thumbnails are read only for those.
     * Best effort: a storage failure leaves the photo ungrouped.
     */
    public function recolouredCandidateId(Media $media): ?int
    {
        $hash = self::normalizeHash($media->perceptual_hash);
        if (! $this->groupable($media, $hash) || $media->isReady() || $media->captured_at === null
            || $media->photo_width === null || $media->photo_height === null || $media->thumbnail_key === null) {
            return null;
        }
        // Completion rechecks storage under lock. Do not spend the optional
        // comparison budget on a missing original or an unusable thumbnail.
        try {
            $storage = app(FileStorageService::class);
            if ($media->trashed() || ! $storage->fileExists($media->disk, $media->object_key)) {
                return null;
            }
            $size = $storage->getFileSize((string) config('media.thumbnail_disk'), $media->thumbnail_key);
            if ($size === null || $size < 1 || $size > $this->thumbnailLimit()) {
                return null;
            }
            // Only one comparison per upload in this window, including concurrent
            // retries. Keep storage reads and GD work outside the Event lock.
            if (! Cache::add('event-recolour:'.$media->ulid, true, 600)) {
                return null;
            }
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
        $query = $this->candidates($media);
        if ($this->hashCandidate($query, (string) $hash) !== null) {
            return null;
        }
        $candidates = (clone $query)->where('captured_at', $media->captured_at)
            ->where('photo_width', $media->photo_width)->where('photo_height', $media->photo_height)
            ->whereNotNull('thumbnail_key')->orderBy('id')->limit(self::RECOLOUR_CANDIDATE_LIMIT)
            ->get(['id', 'thumbnail_key']);
        if ($candidates->isEmpty()) {
            return null;
        }
        try {
            $sample = $this->thumbnailSample($media->thumbnail_key);
            if ($sample === null) {
                return null;
            }
            $best = null;
            $bestScore = RecolourMatch::THRESHOLD;
            foreach ($candidates as $possible) {
                $other = $this->thumbnailSample((string) $possible->thumbnail_key);
                $score = $other === null ? null : RecolourMatch::score($sample, $other);
                if ($score !== null && $score >= $bestScore && ($best === null || $score > $bestScore)) {
                    $best = $possible->id;
                    $bestScore = $score;
                }
            }

            return $best;
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function groupable(Media $media, ?string $hash): bool
    {
        return $media->purpose === MediaPurpose::Event && $media->type === MediaType::Photo
            && self::supportsMime($media->mime_type)
            && $media->event_id !== null && $hash !== null && $media->photo_group_ulid === null;
    }

    /** @return Builder<Media> */
    private function candidates(Media $media): Builder
    {
        return Media::query()->where('purpose', MediaPurpose::Event)->where('type', MediaType::Photo)
            ->whereIn('mime_type', self::MIME_TYPES)
            ->where('user_id', $media->user_id)
            ->where('event_id', $media->event_id)->where('upload_status', 'ready')->whereKeyNot($media->id)
            ->whereNotNull('perceptual_hash');
    }

    /** @param Builder<Media> $query */
    private function hashCandidate(Builder $query, string $hash): ?Media
    {
        // The indexed exact lookup is not restricted by the recent near-match
        // window, so an older exact visual hash remains discoverable.
        $exact = (clone $query)->where('perceptual_hash', $hash)
            // Base64 is case-sensitive; MariaDB's default text collation is
            // not. Keep the indexed lookup and verify exact encoded bytes.
            ->whereRaw('HEX(perceptual_hash) = ?', [strtoupper(bin2hex($hash))]);
        $candidate = (clone $exact)->whereNotNull('photo_group_ulid')->orderBy('id')->first(['id', 'ulid', 'photo_group_ulid'])
            ?? $exact->orderBy('id')->first(['id', 'ulid', 'photo_group_ulid']);
        if ($candidate !== null) {
            return $candidate;
        }
        $distance = self::MAX_DISTANCE + 1;
        foreach ((clone $query)->orderByDesc('id')->limit(self::NEAR_CANDIDATE_LIMIT)->get(['id', 'ulid', 'photo_group_ulid', 'perceptual_hash']) as $possible) {
            $normalized = self::normalizeHash($possible->perceptual_hash);
            $bits = $normalized === null ? null : PerceptualHash::hammingDistance($hash, $normalized);
            if ($bits !== null && $bits <= self::MAX_DISTANCE
                && ($candidate === null || $bits < $distance || ($bits === $distance && $possible->id < $candidate->id))) {
                $candidate = $possible;
                $distance = $bits;
            }
        }

        return $candidate;
    }

    private function thumbnailLimit(): int
    {
        // Thumbnails are about 100 KB; 0 or less configures no upload limit.
        $configured = (int) config('media.thumbnail.max_bytes');

        return $configured > 0 ? min($configured, self::RECOLOUR_THUMBNAIL_MAX_BYTES) : self::RECOLOUR_THUMBNAIL_MAX_BYTES;
    }

    /** @return array{width: int, height: int, rgb: list<array{float, float, float}>}|null */
    private function thumbnailSample(string $key): ?array
    {
        $limit = $this->thumbnailLimit();
        $stream = app(FileStorageService::class)->readStream((string) config('media.thumbnail_disk'), $key);
        if (! is_resource($stream)) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, $limit + 1);
        } finally {
            fclose($stream);
        }

        return $bytes === false || strlen($bytes) > $limit ? null : RecolourMatch::sample($bytes);
    }

    /** @param Builder<Media> $query @return Builder<Media> */
    public function collapse(Builder $query): Builder
    {
        $mimeTypes = "'".implode("','", self::MIME_TYPES)."'";
        $published = "media.type = 'photo' AND media.mime_type IN (".$mimeTypes.") AND media.upload_status = 'ready' AND media.moderation_status = 'approved'";
        $kind = 'CASE WHEN '.$published.' THEN 1 ELSE 0 END';
        // Versions from every uploader the query allows, never others: the
        // window ranks only rows the viewer can already see.
        $key = 'CASE WHEN '.$published.' THEN '.self::GROUP_SQL.' ELSE media.ulid END';
        $ranked = (clone $query)->reorder()->setEagerLoads([])->select('media.id')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY media.event_id, '.$kind.', '.self::OWNER_SQL.', '.$key.' ORDER BY '.$this->rankOrder().') AS version_rank');
        $ids = DB::query()->fromSub($ranked->toBase(), 'ranked_photos')->select('id')->where('version_rank', 1);

        // Select only actual Media columns, never dirty synthetic attributes
        // that a playback-status refresh might accidentally persist.
        return Media::query()->whereIn('media.id', $ids)->setEagerLoads($query->getEagerLoads());
    }

    /** @return Builder<Media> */
    public function visiblePhotos(User $viewer): Builder
    {
        return $this->publishedMedia($viewer)->where('type', MediaType::Photo)->whereIn('mime_type', self::MIME_TYPES);
    }

    /** @return Builder<Media> */
    public function publishedMedia(User $viewer): Builder
    {
        $query = Media::query()->where('purpose', MediaPurpose::Event)
            ->where('upload_status', 'ready')->where('moderation_status', 'approved')->viewableBy($viewer)
            ->whereHas('user', fn (Builder $owner) => $owner->active()->whereNotNull('approved_at'));
        if (app(RestrictionGate::class)->denies($viewer, RestrictionCapability::MediaView)) {
            $query->where('user_id', $viewer->id);
        }

        return $query;
    }

    /**
     * The group a photo's card stands for: the versions group it joined across
     * uploaders ({@see PhotoVersionGroups}), else its uploader's own versions.
     */
    public static function groupKey(Media $media): string
    {
        return $media->version_group_ulid ?? $media->photo_group_ulid ?? $media->ulid;
    }

    /** @param Builder<Media> $query @return Builder<Media> */
    public function inGroup(Builder $query, Media $anchor): Builder
    {
        $key = self::groupKey($anchor);

        $query->where('event_id', $anchor->event_id);
        if ($anchor->version_group_ulid !== null) {
            return $query->where('version_group_ulid', $key);
        }

        return $query->whereNull('version_group_ulid')->where('user_id', $anchor->user_id)
            ->where(fn (Builder $own) => $own->where('photo_group_ulid', $key)
                ->orWhere(fn (Builder $original) => $original->whereNull('photo_group_ulid')->where('ulid', $key)));
    }

    /** @param Builder<Media> $query @return Builder<Media> */
    public function preferredOrder(Builder $query): Builder
    {
        return $query->orderByRaw($this->rankOrder());
    }

    private function rankOrder(): string
    {
        return app(PhotoVersionGroups::class)->rankOrder();
    }

    /** @param Collection<int, Media> $media @return array<int, array<string, mixed>> */
    public function summaries(User $viewer, Collection $media): array
    {
        $photos = $media->filter(fn (Media $item): bool => $item->type === MediaType::Photo && self::supportsMime($item->mime_type) && $item->isReady() && $item->isApprovedContent());
        if ($photos->isEmpty()) {
            return [];
        }
        $query = $this->visiblePhotos($viewer)->where(function (Builder $groups) use ($photos): void {
            foreach ($photos as $photo) {
                $groups->orWhere(fn (Builder $group) => $this->inGroup($group, $photo));
            }
        });
        $partition = 'media.event_id, '.self::OWNER_SQL.', '.self::GROUP_SQL;
        $ranked = $query->select(['media.event_id', 'media.ulid'])->selectRaw(self::OWNER_SQL.' AS version_owner, '.self::GROUP_SQL.' AS photo_root')
            ->selectRaw('COUNT(*) OVER (PARTITION BY '.$partition.') AS visible_count')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY '.$partition.' ORDER BY '.$this->rankOrder().') AS version_rank');
        $groups = DB::query()->fromSub($ranked->toBase(), 'visible_versions')->where('version_rank', 1)->get()->keyBy(fn (object $row): string => $row->event_id.':'.$row->version_owner.':'.$row->photo_root);
        $result = [];
        foreach ($photos as $photo) {
            $group = $groups->get($photo->event_id.':'.($photo->version_group_ulid === null ? $photo->user_id : 0).':'.self::groupKey($photo));
            if ($group !== null && (int) $group->visible_count > 1) {
                $result[$photo->id] = ['visible_count' => (int) $group->visible_count, 'preferred_ulid' => $group->ulid, 'is_preferred' => $group->ulid === $photo->ulid];
            }
        }

        return $result;
    }
}
