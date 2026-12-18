<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventPhotoVersions;
use App\Services\Uploads\UploadDestination;
use App\Support\PerceptualHash;
use Illuminate\Database\Eloquent\Builder;

/**
 * Duplicate detection for uploads. Exact (byte-identical) duplicates are blocked
 * up front; near-duplicates (perceptually similar photos, videos whose source
 * bytes the transcoder hashed to the same content id, and videos it found
 * perceptually similar) are flagged for admin review but never block the
 * upload. All matching is scoped to the same owner — we never reveal whether
 * another user has uploaded a given file — and to the upload's destination
 * ({@see self::similarityScope()}).
 */
class MediaDuplicateService
{
    /**
     * Max bit difference between two 256-bit perceptual hashes for the photos to
     * be treated as near-duplicates (~4% of the bits).
     */
    private const PERCEPTUAL_THRESHOLD = 10;

    /**
     * Max bit difference between two 256-bit PDQ hashes for a per-owner match.
     * 31 is the canonical PDQ "same image" distance (Facebook/ThreatExchange);
     * the per-owner flag tolerates this looser bound because it never blocks and
     * only surfaces for review. The global admin search will want a tighter
     * bound for precision.
     */
    private const PDQ_THRESHOLD = 31;

    /**
     * The selection check and the reservation must agree. Gallery reservations
     * check all of the owner's ready uploads, including those on personas.
     *
     * @return Builder<Media>
     */
    private function exactScope(User $user, MediaPurpose $purpose, ?Event $event = null): Builder
    {
        $query = Media::query()->where('purpose', '!=', MediaPurpose::Chat->value)->where('user_id', $user->id)->where('upload_status', 'ready');

        return match ($purpose) {
            MediaPurpose::Gallery => $query,
            MediaPurpose::Library => $query->whereHas('libraryItems', fn ($q) => $q->where('user_id', $user->id)),
            MediaPurpose::Event => $query->where('event_id', $event?->id ?? throw new \InvalidArgumentException('Missing event.')),
            default => throw new \InvalidArgumentException('Unsupported upload destination.'),
        };
    }

    /**
     * @param  list<string>  $hashes
     * @param  list<int>  $excludeIds
     * @return list<string>
     */
    public function exactDuplicateHashes(User $user, array $hashes, MediaPurpose $purpose, ?Event $event = null, array $excludeIds = []): array
    {
        return $this->exactScope($user, $purpose, $event)
            ->whereNotIn('id', $excludeIds)->whereIn('file_hash', $hashes)->distinct()->pluck('file_hash')->all();
    }

    /**
     * The owner's existing, completed, byte-identical upload, if any. Used to
     * reject an exact re-upload before a new pending row is created.
     */
    public function findExactDuplicate(User $user, ?string $fileHash, ?int $excludeId = null): ?Media
    {
        if ($fileHash === null || $fileHash === '') {
            return null;
        }

        return $this->exactScope($user, MediaPurpose::Gallery)
            ->where('file_hash', $fileHash)
            ->when($excludeId !== null, fn ($q) => $q->whereKeyNot($excludeId))
            ->first();
    }

    /**
     * The owner's completed byte-identical upload already shared in this event,
     * if any. Scoped to the event: the same photo in the owner's gallery or in
     * another event lives under a different audience, so it is not a duplicate.
     */
    public function findExactDuplicateInEvent(User $user, ?string $fileHash, Event $event, ?int $excludeId = null): ?Media
    {
        if ($fileHash === null || $fileHash === '') {
            return null;
        }

        return $this->exactScope($user, MediaPurpose::Event, $event)
            ->where('file_hash', $fileHash)
            ->when($excludeId !== null, fn ($q) => $q->whereKeyNot($excludeId))
            ->first();
    }

    /**
     * The owner's completed byte-identical upload already in their library, if
     * any. Only media the owner uploaded counts, never an item they saved from
     * someone else, so this stays an owner-scoped answer like every other check.
     */
    public function findExactDuplicateInLibrary(User $user, ?string $fileHash, ?int $excludeId = null): ?Media
    {
        if ($fileHash === null || $fileHash === '') {
            return null;
        }

        return $this->exactScope($user, MediaPurpose::Library)
            ->where('file_hash', $fileHash)
            ->when($excludeId !== null, fn ($q) => $q->whereKeyNot($excludeId))
            ->first();
    }

    /**
     * The owner's byte-identical upload already in a Submit destination, in
     * the scope its strategy owns: the gallery check for the profile, the
     * event's own check for an event, and the Library check for a collection.
     * Submit runs it for the final destination, excluding the row being
     * submitted.
     */
    public function findExactDuplicateInDestination(User $user, ?string $fileHash, UploadDestination $destination, ?int $excludeId = null): ?Media
    {
        return $destination->strategy->findExactDuplicate($user, $fileHash, $destination, $excludeId);
    }

    /**
     * A private upload is checked in its intended destination, not in the
     * gallery it is stored in until Submit: a photo already in the owner's
     * gallery may still be uploaded for an event. The owner's own unsubmitted
     * uploads count as well, wherever they were meant to go, because Submit
     * can adopt one instead of storing the bytes twice.
     */
    public function findExactDuplicateForPrivateUpload(User $user, ?string $fileHash, ?UploadDestination $destination): ?Media
    {
        if ($fileHash === null || $fileHash === '') {
            return null;
        }

        return ($destination === null ? null : $this->findExactDuplicateInDestination($user, $fileHash, $destination))
            ?? $this->unsubmittedScope($user)->where('file_hash', $fileHash)->orderBy('id')->first();
    }

    /**
     * The selection check for private uploads, agreeing with
     * findExactDuplicateForPrivateUpload().
     *
     * @param  list<string>  $hashes
     * @return list<string>
     */
    public function exactDuplicateHashesForPrivateUpload(User $user, array $hashes, ?UploadDestination $destination): array
    {
        $inDestination = $destination === null ? [] : $destination->strategy->exactDuplicateHashes($user, $hashes, $destination);
        $unsubmitted = $this->unsubmittedScope($user)->whereIn('file_hash', $hashes)->distinct()->pluck('file_hash')->all();

        return array_values(array_unique([...$inDestination, ...$unsubmitted]));
    }

    /**
     * When the event changes, recheck finished and resumed drafts using
     * their stored hashes. Only return the owner's matching draft identifiers.
     *
     * @param  list<string>  $ulids
     * @return list<string>
     */
    public function draftsAlreadyInEvent(User $user, Event $event, array $ulids): array
    {
        $drafts = $this->unsubmittedScope($user)->whereIn('ulid', $ulids)->whereNotNull('file_hash')
            ->pluck('file_hash', 'ulid');
        $matches = $this->exactDuplicateHashes($user, $drafts->values()->all(), MediaPurpose::Event, $event);

        return array_keys(array_intersect($drafts->all(), $matches));
    }

    /**
     * The owner's own ready, untrashed uploads with these hashes, newest
     * first, at most $perHash each: what a selection check may say about a
     * match. Never another account's media.
     *
     * @param  list<string>  $hashes
     * @return array<string, list<Media>>
     */
    public function ownMatches(User $user, array $hashes, int $perHash = 5): array
    {
        $matches = [];
        $rows = Media::query()->where('user_id', $user->id)->where('upload_status', 'ready')
            ->whereIn('purpose', [MediaPurpose::Gallery->value, MediaPurpose::Event->value, MediaPurpose::Library->value])
            ->whereIn('file_hash', $hashes)
            ->with(['character:id,is_linked', 'event:id,ulid',
                'libraryItems' => fn ($items) => $items->where('user_id', $user->id)->select(['user_id', 'media_id', 'ulid']),
            ])
            ->orderByDesc('id')->limit(count($hashes) * $perHash)
            ->get();
        foreach ($rows as $media) {
            $hash = (string) $media->file_hash;
            if (count($matches[$hash] ?? []) < $perHash) {
                $matches[$hash][] = $media;
            }
        }

        return $matches;
    }

    /** @return Builder<Media> */
    private function unsubmittedScope(User $user): Builder
    {
        return Media::query()->where('user_id', $user->id)->where('upload_status', 'ready')
            ->where('purpose', MediaPurpose::Gallery->value)->whereNull('submitted_at');
    }

    /**
     * The media a near-duplicate flag may compare this item against: the
     * owner's own media in the same destination. Gallery items compare with the
     * owner's gallery; Library items with the owner's own uploads that are in
     * their Library. Event photos are grouped as versions of one another by
     * {@see EventPhotoVersions} instead, and a profile
     * picture replaces its predecessor, so neither is ever flagged (null).
     *
     * @return Builder<Media>|null
     */
    public function similarityScope(Media $media): ?Builder
    {
        return $this->similarityPool($media)?->whereKeyNot($media->id);
    }

    /** @return Builder<Media>|null */
    private function similarityPool(Media $media): ?Builder
    {
        if ($media->user_id === null) {
            return null;
        }

        $query = Media::query()
            ->where('user_id', $media->user_id)
            ->where('type', $media->type->value)
            ->where('upload_status', 'ready');

        return match ($media->purpose) {
            MediaPurpose::Gallery => $query->where('purpose', MediaPurpose::Gallery->value),
            MediaPurpose::Library => $query->whereHas('libraryItems', fn ($q) => $q->where('user_id', $media->user_id)),
            default => null,
        };
    }

    /**
     * Flag a freshly stored photo as a likely duplicate of the owner's nearest
     * existing photo in the same destination within the perceptual threshold.
     * No-op for videos, when the hash is missing, for destinations that are
     * never flagged, or when nothing is close enough.
     */
    public function flagPerceptualDuplicate(Media $media): void
    {
        $this->flagSubmittedDuplicates([$media]);
    }

    /**
     * Private drafts were already in their owner's gallery before Submit,
     * including later files in this batch. Fetch one extra candidate to
     * preserve the per-file limit after excluding the file itself.
     *
     * @param  list<Media>  $media  Locked rows for one owner and destination
     */
    public function flagSubmittedDuplicates(array $media): void
    {
        $photos = array_filter($media, static fn (Media $item): bool => $item->type === MediaType::Photo
            && $item->perceptual_hash !== null && $item->duplicate_of_media_id === null);
        if ($photos === []) {
            return;
        }
        $first = reset($photos);
        $scope = $this->similarityPool($first);
        if ($scope === null) {
            return;
        }

        $limit = self::candidateLimit();
        $candidates = $scope->whereNotNull('perceptual_hash')->orderByDesc('id')->limit($limit + 1)
            ->toBase()->pluck('perceptual_hash', 'id')->all();
        $recent = array_map(PerceptualHash::decode(...), $candidates);

        foreach ($photos as $photo) {
            if ($photo->user_id !== $first->user_id || $photo->purpose !== $first->purpose) {
                throw new \LogicException('A duplicate scan must stay within one owner and destination.');
            }
            $bytes = PerceptualHash::decode($photo->perceptual_hash);
            $match = PerceptualHash::nearest($bytes, $recent, self::PERCEPTUAL_THRESHOLD, $limit, $photo->id);
            if ($match !== null) {
                $photo->forceFill(['duplicate_of_media_id' => $match])->save();
            }
        }
    }

    /**
     * Flag a freshly hashed photo as a likely duplicate of the owner's nearest
     * photo in the same destination within the PDQ threshold. The PDQ hash
     * (computed by the out-of-band image worker) is more robust than the client
     * blockhash, so it catches re-uploads the perceptual_hash pass misses. The
     * hash of the picture inside a solid border counts too, so a screenshot of
     * a photo and the photo itself match ({@see Media::pdqHashes()}). No-op
     * for videos, when the PDQ hash is missing, or for destinations that are
     * never flagged. The global cross-account search is admin-only and lives
     * elsewhere.
     */
    public function flagPdqDuplicate(Media $media): void
    {
        if ($media->type !== MediaType::Photo || $media->pdq_hash === null) {
            return;
        }
        $scope = $this->similarityScope($media);
        if ($scope === null) {
            return;
        }

        $candidates = $scope
            ->whereNotNull('pdq_hash')
            ->orderByDesc('id')
            ->limit(self::candidateLimit())
            ->get(['id', 'pdq_hash', 'border_pdq_hash', 'duplicate_of_media_id', 'user_id', 'type', 'purpose'])
            ->sortBy('id');

        $best = null;
        $bestDistance = null;
        foreach ($candidates as $candidate) {
            $distance = PerceptualHash::closestHammingDistanceHex($media->pdqHashes(), $candidate->pdqHashes());
            if ($distance === null || $distance > self::PDQ_THRESHOLD) {
                continue;
            }
            if ($bestDistance === null || $distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $candidate;
            }
        }

        if ($best !== null) {
            $this->flagNewerOfPair($media, $best);
        }
    }

    /**
     * Flag a video as a likely duplicate of the owner's earlier video in the
     * same destination whose source bytes hashed to the same content id. The
     * transcoder's v1 content id is the SHA-256 of the source bytes, so this
     * catches byte-identical sources, not re-encodes of the same clip; those are
     * {@see self::flagSimilarVideo()}'s job. No-op if already flagged.
     */
    public function flagContentDuplicate(Media $video): void
    {
        if ($video->hls_content_id === null || $video->duplicate_of_media_id !== null) {
            return;
        }
        $scope = $this->similarityScope($video);
        if ($scope === null) {
            return;
        }

        $match = $scope
            ->where('hls_content_id', $video->hls_content_id)
            ->orderBy('id')
            ->first(['id']);

        if ($match !== null) {
            $video->forceFill(['duplicate_of_media_id' => $match->id])->save();
        }
    }

    /**
     * Flag videos the transcoder found perceptually similar (a re-encode, trim
     * or recompression of the same clip), from the content ids its
     * metadata.json `perceptualMatches` named and the app cached in
     * `hls_similar_content_ids`. The transcoder only compares against content
     * encoded before, so both directions are checked: this video's list naming
     * an owner's video, and an owner's video whose list names this one. Every
     * candidate stays within this video's owner and destination; the transcoder
     * compares across the whole bucket, so its list alone proves nothing.
     */
    public function flagSimilarVideo(Media $video): void
    {
        if (! $video->type->isVideo() || $video->hls_content_id === null) {
            return;
        }
        $scope = $this->similarityScope($video);
        if ($scope === null) {
            return;
        }

        $columns = ['id', 'hls_content_id', 'duplicate_of_media_id', 'user_id', 'type', 'purpose'];
        $similar = $video->hls_similar_content_ids ?? [];
        if ($similar !== []) {
            $forward = (clone $scope)
                ->whereIn('hls_content_id', $similar)
                ->limit(self::candidateLimit())
                ->get($columns)
                // The transcoder lists the closest match first.
                ->sortBy(fn (Media $candidate): int => (int) array_search($candidate->hls_content_id, $similar, true));
            foreach ($forward as $candidate) {
                $this->flagNewerOfPair($video, $candidate);
            }
        }

        $reverse = (clone $scope)
            ->whereJsonContains('hls_similar_content_ids', $video->hls_content_id)
            ->orderBy('id')
            ->limit(self::candidateLimit())
            ->get($columns);
        foreach ($reverse as $candidate) {
            $this->flagNewerOfPair($video, $candidate);
        }
    }

    /**
     * Point the newer (higher id) item of a matched pair at the older one,
     * whichever of the two was resolved first, so a flag never names an
     * original as a duplicate of a later upload. Never overwrites an existing
     * flag, and only flags when the older item is within the newer one's own
     * destination: `$media` chose `$other` from its scope, which is not always
     * the other way round (a gallery photo saved to the Library is in the
     * Library's scope; a Library upload is not in the gallery's).
     */
    private function flagNewerOfPair(Media $media, Media $other): void
    {
        [$newer, $older] = $media->id > $other->id ? [$media, $other] : [$other, $media];
        if ($newer->duplicate_of_media_id !== null) {
            return;
        }
        if ($newer !== $media && ! (bool) $this->similarityScope($newer)?->whereKey($older->id)->exists()) {
            return;
        }

        $newer->forceFill(['duplicate_of_media_id' => $older->id])->save();
        // Keep the in-memory copy current so a later pair in the same pass
        // does not flag it again.
        $newer->duplicate_of_media_id = $older->id;
    }

    /**
     * Photos compared per duplicate check: the owner's most recent ones. A
     * library this size or smaller is compared in full, as before; beyond it a
     * re-upload of a much older photo is no longer flagged, which bounds the
     * work one upload request can cause.
     */
    private static function candidateLimit(): int
    {
        return max(1, (int) config('media.duplicate_candidate_limit', 5000));
    }
}
