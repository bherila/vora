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
use App\Support\HideGraph;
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
    private const OWNER_SQL = 'CASE WHEN media.curated_group_ulid IS NULL AND media.version_group_ulid IS NULL THEN media.user_id ELSE 0 END';

    private const GROUP_SQL = 'COALESCE(media.curated_group_ulid, media.version_group_ulid, media.photo_group_ulid, media.ulid)';

    public static function supportsMime(string $mime): bool
    {
        return in_array($mime, self::MIME_TYPES, true);
    }

    public static function normalizeHash(?string $hash): ?string
    {
        $bytes = self::decodeHash($hash);

        return $bytes === null ? null : base64_encode($bytes);
    }

    private static function decodeHash(?string $hash): ?string
    {
        $bytes = PerceptualHash::decode($hash);

        return $bytes !== null && strlen($bytes) === 32 ? $bytes : null;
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

    public static function originalName(string $name, string $suffix): ?string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
        if ($suffix === '' || ! str_ends_with($stem, $suffix) || $stem === $suffix) {
            return null;
        }

        return substr($stem, 0, -strlen($suffix)).($extension === '' ? '' : '.'.$extension);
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
        $this->groupSubmittedPhotos([$media]);
        if ($media->photo_group_ulid === null && $recolouredId !== null && $media->thumbnail_key !== null) {
            $candidate = $this->candidates($media)->whereKey($recolouredId)->first(['id', 'ulid', 'photo_group_ulid']);
            if ($candidate !== null) {
                $this->join($media, $candidate->photo_group_ulid ?? $candidate->ulid);
            }
        }
    }

    /**
     * The drafts have all been saved as Event media. Start with the pool
     * before Submit and introduce them in submission order, as though each
     * had been grouped immediately after its own save.
     *
     * @param  list<Media>  $media  Locked rows for one owner and Event
     */
    public function groupSubmittedPhotos(array $media): void
    {
        $photos = $hashes = $decoded = [];
        $first = null;
        foreach ($media as $photo) {
            if (! $this->eventPhoto($photo) || ! $photo->isReady() || $photo->perceptual_hash === null) {
                continue;
            }
            $first ??= $photo;
            if ($photo->user_id !== $first->user_id || $photo->event_id !== $first->event_id) {
                throw new \LogicException('An Event grouping pass must stay within one uploader and Event.');
            }
            $photos[$photo->id] = $photo;
            $bytes = $decoded[$photo->id] = self::decodeHash($photo->perceptual_hash);
            if ($bytes !== null) {
                $hashes[$photo->id] = base64_encode($bytes);
            }
        }
        if ($first === null || $hashes === []) {
            return;
        }

        $pool = $this->candidates($first, array_keys($photos));
        $exact = $this->exactMatches($pool, array_values(array_unique($hashes)));
        // Skip the recent scan when all inputs already have exact matches.
        [$recent, $roots] = array_diff($hashes, array_keys($exact)) === [] ? [[], []] : $this->recentMatches($pool);
        foreach ($photos as $id => $photo) {
            $hash = $hashes[$id] ?? null;
            $bytes = $decoded[$id];
            if ($hash !== null && $photo->photo_group_ulid === null) {
                $match = $exact[$hash]['root'] ?? null;
                if ($match === null) {
                    $near = PerceptualHash::nearest($bytes, $recent, self::MAX_DISTANCE, self::NEAR_CANDIDATE_LIMIT);
                    $match = $near === null ? null : $roots[$near];
                }
                if ($match !== null) {
                    $this->join($photo, $match);
                }
            }
            // A grouped exact match wins over an ungrouped one, then the oldest id wins.
            $roots[$id] = $photo->photo_group_ulid ?? $photo->ulid;
            $rank = [$photo->photo_group_ulid === null, $id];
            if ($hash !== null && $photo->perceptual_hash === $hash && (! isset($exact[$hash]) || $rank < $exact[$hash]['rank'])) {
                $exact[$hash] = ['rank' => $rank, 'root' => $roots[$id]];
            }
            $recent[$id] = $bytes;
            krsort($recent, SORT_NUMERIC);
        }
    }

    private function join(Media $media, string $root): void
    {
        // Only the new locked row changes. An unmatched root implicitly owns its ULID.
        $media->photo_group_ulid = $root;
        $media->saveQuietly();
        if ($media->version_group_ulid !== null || $media->version_sha256 !== null) {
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
        if (isset($this->exactMatches($query, [(string) $hash])[$hash])) {
            return null;
        }
        [$recent] = $this->recentMatches($query);
        if (PerceptualHash::nearest(PerceptualHash::decode($hash), $recent, self::MAX_DISTANCE, self::NEAR_CANDIDATE_LIMIT) !== null) {
            return null;
        }

        return $this->compareThumbnails($media, $query, false)['candidate']?->id;
    }

    /**
     * The reviewed-photo worker also sees batches adopted through Submit.
     * Read storage before the publication lock, and compare only older photos
     * so two workers cannot point a pair at one another.
     *
     * @return array{score:?int,candidate:?Media}
     */
    public function inspect(Media $media, bool $compare = true): array
    {
        if (! $this->eventPhoto($media) || ! $media->isReady() || ! $media->isApprovedContent() || ! $media->thumbnail_key) {
            return ['score' => null, 'candidate' => null];
        }
        $query = $compare && $media->curated_group_ulid === null && $this->groupable($media, self::normalizeHash($media->perceptual_hash))
            && $media->captured_at && $media->photo_width && $media->photo_height
            ? $this->candidates($media)->where('id', '<', $media->id)->whereNull('curated_group_ulid')->where('moderation_status', ModerationStatus::Approved)
            : null;

        return $this->compareThumbnails($media, $query, true);
    }

    /** @param Builder<Media>|null $query
     * @return array{score:?int,candidate:?Media}
     */
    private function compareThumbnails(Media $media, ?Builder $query, bool $measure): array
    {
        $result = ['score' => null, 'candidate' => null];
        $candidates = $query?->where('captured_at', $media->captured_at)
            ->where('photo_width', $media->photo_width)->where('photo_height', $media->photo_height)
            ->whereNotNull('thumbnail_key')->orderBy('id')->limit(self::RECOLOUR_CANDIDATE_LIMIT)
            ->get(['id', 'ulid', 'thumbnail_key', 'photo_group_ulid']);
        if (! $measure && ! $candidates?->count()) {
            return $result;
        }
        try {
            $sample = $this->thumbnailSample($media->thumbnail_key);
            if ($sample === null) {
                return $result;
            }
            $result['score'] = RecolourMatch::colourScore($sample);
            $bestScore = RecolourMatch::THRESHOLD;
            foreach ($candidates ?? [] as $possible) {
                $other = $this->thumbnailSample((string) $possible->thumbnail_key);
                $score = $other === null ? null : RecolourMatch::score($sample, $other);
                if ($score !== null && $score >= $bestScore && ($result['candidate'] === null || $score > $bestScore)) {
                    $result['candidate'] = $possible;
                    $bestScore = $score;
                }
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        return $result;
    }

    /** Recheck both inputs after the background worker takes the publication lock.
     * @param  array{score:?int,candidate:?Media}  $inspection
     */
    public function applyInspection(Media $current, Media $before, array $inspection): void
    {
        if (! $this->eventPhoto($current) || ! $current->isApprovedContent() || $current->thumbnail_key !== $before->thumbnail_key
            || $current->event_id !== $before->event_id || $current->user_id !== $before->user_id) {
            return;
        }
        if ($inspection['score'] !== null) {
            $current->photo_colour_score = $inspection['score'];
        }
        $candidate = $inspection['candidate'];
        if ($candidate && $current->curated_group_ulid === null && $current->photo_group_ulid === null
            && $current->captured_at !== null && $this->candidates($current)->whereKey($candidate->id)
                ->whereNull('curated_group_ulid')->where('moderation_status', ModerationStatus::Approved)
                ->where('thumbnail_key', $candidate->thumbnail_key)->where('photo_group_ulid', $candidate->photo_group_ulid)
                ->where('captured_at', $current->captured_at)->where('photo_width', $current->photo_width)
                ->where('photo_height', $current->photo_height)->lockForUpdate()->exists()) {
            $current->photo_group_ulid = $candidate->photo_group_ulid ?? $candidate->ulid;
        }
        if ($current->isDirty(['photo_colour_score', 'photo_group_ulid'])) {
            $current->saveQuietly();
        }
    }

    private function groupable(Media $media, ?string $hash): bool
    {
        return $this->eventPhoto($media) && $hash !== null && $media->photo_group_ulid === null;
    }

    private function eventPhoto(Media $media): bool
    {
        return $media->purpose === MediaPurpose::Event && $media->type === MediaType::Photo
            && self::supportsMime($media->mime_type) && $media->event_id !== null;
    }

    /**
     * @param  list<int>|null  $exclude
     * @return Builder<Media>
     */
    private function candidates(Media $media, ?array $exclude = null): Builder
    {
        return Media::query()->where('purpose', MediaPurpose::Event)->where('type', MediaType::Photo)
            ->whereIn('mime_type', self::MIME_TYPES)
            ->where('user_id', $media->user_id)
            ->where('event_id', $media->event_id)->where('upload_status', 'ready')->whereKeyNot($exclude ?? $media->id)
            ->whereNotNull('perceptual_hash');
    }

    /**
     * Find one winner per encoded hash even outside the recent window.
     * Keep the indexed lookup. HEX separates case variants under MariaDB's
     * default collation, and the PHP map looks up the exact encoded bytes.
     *
     * @param  Builder<Media>  $query
     * @param  list<string>  $hashes
     * @return array<string, array{root: string, rank: array{bool,int}}>
     */
    private function exactMatches(Builder $query, array $hashes): array
    {
        $ids = (clone $query)->whereIn('perceptual_hash', $hashes)
            ->whereIn(DB::raw('HEX(perceptual_hash)'), array_map(static fn (string $hash): string => strtoupper(bin2hex($hash)), $hashes))
            ->selectRaw('COALESCE(MIN(CASE WHEN photo_group_ulid IS NOT NULL THEN id END), MIN(id))')
            ->groupByRaw('HEX(perceptual_hash)');
        $matches = [];
        foreach (Media::whereIn('id', $ids->toBase())->toBase()->get(['id', 'ulid', 'photo_group_ulid', 'perceptual_hash']) as $row) {
            $matches[$row->perceptual_hash] = [
                'root' => $row->photo_group_ulid ?? $row->ulid,
                'rank' => [$row->photo_group_ulid === null, $row->id],
            ];
        }

        return $matches;
    }

    /**
     * @param  Builder<Media>  $query
     * @return array{array<int, ?string>, array<int, string>}
     */
    private function recentMatches(Builder $query): array
    {
        $recent = $roots = [];
        $rows = (clone $query)->orderByDesc('id')->limit(self::NEAR_CANDIDATE_LIMIT)
            ->toBase()->get(['id', 'ulid', 'photo_group_ulid', 'perceptual_hash']);
        foreach ($rows as $row) {
            $recent[$row->id] = self::decodeHash($row->perceptual_hash);
            $roots[$row->id] = $row->photo_group_ulid ?? $row->ulid;
        }

        return [$recent, $roots];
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

    /**
     * Restrict to the caller's candidates before computing either the number
     * of uploaders or the winner. Keep the two window passes narrow.
     *
     * @param  Builder<Media>  $query
     */
    private function ranked(Builder $query): \Illuminate\Database\Query\Builder
    {
        $mimeTypes = "'".implode("','", self::MIME_TYPES)."'";
        $published = "media.type = 'photo' AND media.mime_type IN (".$mimeTypes.") AND media.upload_status = 'ready' AND media.moderation_status = 'approved'";
        $kind = 'CASE WHEN '.$published.' THEN 1 ELSE 0 END';
        // Versions from every uploader the query allows, never others: the
        // window ranks only rows the viewer can already see.
        $key = 'CASE WHEN '.$published.' THEN '.self::GROUP_SQL.' ELSE media.ulid END';
        $group = 'media.event_id, '.$kind.', '.self::OWNER_SQL.', '.$key;
        $rows = (clone $query)->reorder()->setEagerLoads([])->select([
            'media.id', 'media.event_id', 'media.ulid', 'media.version_inherited', 'media.version_cover', 'media.version_sha256',
            'media.version_width', 'media.version_height', 'media.photo_pixel_area', 'media.photo_metadata_score', 'media.photo_colour_score',
        ])->selectRaw($kind.' AS version_kind, '.self::OWNER_SQL.' AS version_owner, '.$key.' AS photo_root')
            ->selectRaw('MIN(media.user_id) OVER (PARTITION BY '.$group.') <> MAX(media.user_id) OVER (PARTITION BY '.$group.') AS mixed_owners')
            ->selectRaw('COUNT(*) OVER (PARTITION BY '.$group.') AS visible_count');
        $order = app(PhotoVersionGroups::class)->rankOrder(event: true);

        return DB::query()->fromSub($rows->toBase(), 'media')
            ->select(['id', 'ulid', 'event_id', 'version_owner', 'photo_root', 'visible_count'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY event_id, version_kind, version_owner, photo_root ORDER BY '.$order.') AS version_rank');
    }

    /** @param Builder<Media> $query @return Builder<Media> */
    public function collapse(Builder $query): Builder
    {
        $ids = DB::query()->fromSub($this->ranked($query), 'ranked_photos')->select('id')->where('version_rank', 1);

        // Select only actual Media columns, never dirty synthetic attributes
        // that a playback-status refresh might accidentally persist.
        return Media::query()->whereIn('media.id', $ids)->setEagerLoads($query->getEagerLoads());
    }

    /** @return Builder<Media> */
    public function visiblePhotos(User $viewer): Builder
    {
        return $this->publishedMedia($viewer)->where('type', MediaType::Photo)->whereIn('mime_type', self::MIME_TYPES);
    }

    /**
     * Event media that is published at all, whoever is looking.
     *
     * @return Builder<Media>
     */
    public function published(): Builder
    {
        return Media::query()->where('purpose', MediaPurpose::Event)
            ->where('upload_status', 'ready')->where('moderation_status', 'approved')
            ->whereHas('user', fn (Builder $owner) => $owner->active()->whereNotNull('approved_at'));
    }

    /** @return Builder<Media> */
    public function publishedMedia(User $viewer): Builder
    {
        $query = $this->published()->viewableBy($viewer);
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
        return $media->curated_group_ulid ?? $media->version_group_ulid ?? $media->photo_group_ulid ?? $media->ulid;
    }

    /** Same partition as the gallery window, including uploader for owner-only versions. */
    public static function partitionKey(Media $photo): string
    {
        return $photo->event_id.':'.($photo->curated_group_ulid === null && $photo->version_group_ulid === null ? $photo->user_id : 0).':'.self::groupKey($photo);
    }

    /** @param Builder<Media> $query @return Builder<Media> */
    public function inGroup(Builder $query, Media $anchor): Builder
    {
        $key = self::groupKey($anchor);

        $query->where('event_id', $anchor->event_id);
        if ($anchor->curated_group_ulid !== null) {
            return $query->where('curated_group_ulid', $key);
        }
        $query->whereNull('curated_group_ulid');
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
        $order = DB::query()->fromSub($this->ranked($query), 'ranked_photos')->selectRaw('id AS ranked_id, version_rank');

        return $query->joinSub($order, 'ordered', 'media.id', '=', 'ordered.ranked_id')->select('media.*')->orderBy('ordered.version_rank');
    }

    /**
     * Counts only versions the viewer has not hidden ({@see HideGraph}).
     *
     * @param  Collection<int, Media>  $media
     * @param  string|null  $exceptHide  The hide of an item that is being shown once
     * @return array<int, array<string, mixed>>
     */
    public function summaries(User $viewer, Collection $media, bool $ownOnly = false, ?string $exceptHide = null): array
    {
        $photos = $media->filter(fn (Media $item): bool => $item->type === MediaType::Photo && self::supportsMime($item->mime_type) && $item->isReady() && $item->isApprovedContent());
        if ($photos->isEmpty()) {
            return [];
        }
        $query = $this->visiblePhotos($viewer)->when($ownOnly, fn ($q) => $q->where('media.user_id', $viewer->id))->where(function (Builder $groups) use ($photos): void {
            foreach ($photos as $photo) {
                $groups->orWhere(fn (Builder $group) => $this->inGroup($group, $photo));
            }
        });
        HideGraph::excludeHidden($query, $viewer->id, $exceptHide);
        $groups = DB::query()->fromSub($this->ranked($query), 'visible_versions')->where('version_rank', 1)->get()->keyBy(fn (object $row): string => $row->event_id.':'.$row->version_owner.':'.$row->photo_root);
        $result = [];
        foreach ($photos as $photo) {
            $group = $groups->get(self::partitionKey($photo));
            if ($group !== null && (int) $group->visible_count > 1) {
                $result[$photo->id] = ['visible_count' => (int) $group->visible_count, 'preferred_ulid' => $group->ulid, 'is_preferred' => $group->ulid === $photo->ulid];
            }
        }

        return $result;
    }
}
