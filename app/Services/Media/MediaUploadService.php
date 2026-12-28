<?php

namespace App\Services\Media;

use App\Enums\Audience;
use App\Enums\MediaDerivativeKind;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Jobs\PrepareVideoForReview;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventCaptureWindow;
use App\Services\Events\EventPhotoVersions;
use App\Services\FileStorageService;
use App\Services\Uploads\UploadReminders;
use App\Support\CaptureTime;
use App\Support\HeifPhoto;
use App\Support\LivePhoto;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Orchestrates direct-to-storage uploads: it creates a pending media record,
 * hands back a presigned PUT URL, and later confirms the object landed.
 *
 * @phpstan-type SignedReservation array{
 *     media: Media,
 *     upload_url: string,
 *     upload_headers: array<string, string>,
 *     thumbnail_upload_url: ?string,
 *     thumbnail_upload_headers: ?array<string, string>,
 *     display_upload_url: ?string,
 *     display_upload_headers: ?array<string, string>,
 *     live_upload_url: ?string,
 *     live_upload_headers: ?array<string, string>,
 * }
 */
class MediaUploadService
{
    public function __construct(
        private readonly FileStorageService $storage,
        private readonly AccountStorageQuota $quota,
    ) {}

    /**
     * Map of every allowed MIME type to its canonical file extension, used to
     * build the stored object key independent of the client-supplied filename.
     * Each extension must be one the transcoder or image-hashing worker scans.
     */
    private const EXTENSION_BY_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
        'video/x-matroska' => 'mkv',
    ];

    /** Content type of every client-generated thumbnail/poster derivative. */
    private const THUMBNAIL_MIME = 'image/jpeg';

    /**
     * Create a pending media record and return it alongside a presigned upload
     * URL. When $perceptualHash is supplied (photos) it is persisted for future
     * near-duplicate detection. When $wantsThumbnail is true a second presigned
     * URL is returned for the client-generated JPEG thumbnail/poster, which is
     * stored on the dedicated thumbnail disk. When $wantsDisplay is true (photos
     * only) a third is returned for the photo's display copy, the ≤2048px JPEG
     * viewers show instead of the original; a HEIC/HEIF photo must send one.
     *
     * An Event upload whose capture time is outside the Event's capture
     * window is refused with a 422 before anything is reserved or signed
     * (EventCaptureWindow). Only the operator's import command sets
     * $captureWindowExempt.
     *
     * @param  list<int>  $interestIds
     * @param  array{filename: string, content_type: string, size: int, content_id: ?string}|null  $liveClip
     * @return SignedReservation
     */
    public function createPendingUpload(
        User $user,
        MediaType $type,
        string $filename,
        string $mimeType,
        ?string $title,
        Audience $audience,
        array $interestIds,
        bool $wantsThumbnail = false,
        ?string $perceptualHash = null,
        MediaPurpose $purpose = MediaPurpose::Gallery,
        bool $discoverable = true,
        ?int $characterId = null,
        ?string $fileHash = null,
        ?int $expectedSizeBytes = null,
        bool $announceOnApproval = false,
        ?int $thumbnailSizeBytes = null,
        ?int $eventId = null,
        ?array $photoMetadata = null,
        ?string $capturedAt = null,
        ?string $uploadBatch = null,
        ?array $liveClip = null,
        bool $wantsDisplay = false,
        ?int $displaySizeBytes = null,
        bool $submitted = true,
        ?string $sourcePath = null,
        bool $captureWindowExempt = false,
    ): array {
        return DB::transaction(function () use ($user, $type, $filename, $mimeType, $title, $audience, $interestIds, $wantsThumbnail, $perceptualHash, $purpose, $discoverable, $characterId, $fileHash, $expectedSizeBytes, $announceOnApproval, $thumbnailSizeBytes, $eventId, $photoMetadata, $capturedAt, $uploadBatch, $liveClip, $wantsDisplay, $displaySizeBytes, $submitted, $sourcePath, $captureWindowExempt): array {
            $user = $this->quota->lock($user);
            if (! $submitted) {
                // Private until Submit (docs/media/upload-draft-review.md):
                // only the owner sees it, and nothing announces it, lists it
                // or attaches it to a persona whatever the caller passed.
                if ($purpose !== MediaPurpose::Gallery) {
                    throw new \InvalidArgumentException('Only gallery media can wait for Submit.');
                }
                $audience = Audience::SpecificPeople;
                $discoverable = false;
                $announceOnApproval = false;
                $characterId = null;
                $interestIds = [];
            }
            if ($purpose === MediaPurpose::Event) {
                // Bind the immutable event ACL before an object key or URL can
                // escape. Admin membership edits lock users before this row too.
                $event = Event::query()->whereKey($eventId)->lockForUpdate()->first();
                abort_unless(app(EventAccess::class)->canView($user, $event), 404, __('Not found.'));
                // The Event's capture-time rule, before any key or URL exists.
                $eventCapturedAt = CaptureTime::parse($capturedAt, $event->timezone);
                if (! $captureWindowExempt) {
                    app(EventCaptureWindow::class)->assertAccepts($event, $user, $eventCapturedAt);
                }
                $audience = Audience::Everyone;
                $discoverable = false;
                $announceOnApproval = false;
                $characterId = null;
                $interestIds = [];
            } elseif ($eventId !== null) {
                throw new \InvalidArgumentException('Only Event media may reference an event.');
            }
            if ($liveClip !== null && $type !== MediaType::Photo) {
                throw new \InvalidArgumentException('Only a photo can carry a Live clip.');
            }
            // The clip is part of the item: reserve both halves together.
            $this->quota->assertCanGrow($user, $expectedSizeBytes === null ? null : $expectedSizeBytes + (int) ($liveClip['size'] ?? 0));
            // Each presigned PUT is bound to an exact byte length, so the sizes
            // must be known up front (the request validates them against limits).
            if ($expectedSizeBytes === null || $expectedSizeBytes < 1) {
                throw new \InvalidArgumentException('An upload must declare its size before it can be presigned.');
            }
            $wantsThumbnail = $wantsThumbnail && $thumbnailSizeBytes !== null && $thumbnailSizeBytes > 0;
            $wantsDisplay = $wantsDisplay && $type === MediaType::Photo && $displaySizeBytes !== null && $displaySizeBytes > 0;
            if ($type === MediaType::Photo && HeifPhoto::isMimeType($mimeType) && ! $wantsDisplay) {
                throw new \InvalidArgumentException('HEIC/HEIF photos require a JPEG display preview.');
            }

            $ulid = (string) Str::ulid();
            $key = MediaObjectKeys::original($type, $user->id, $ulid, $this->extensionFor($filename, $mimeType));
            $thumbnailKey = $wantsThumbnail ? MediaObjectKeys::thumbnail($ulid) : null;
            $displayKey = $wantsDisplay ? MediaObjectKeys::display($ulid) : null;
            $liveKey = $liveClip === null ? null : MediaObjectKeys::liveClip($user->id, $ulid, $this->extensionFor($liveClip['filename'], $liveClip['content_type']));
            if ($purpose === MediaPurpose::Event && $type === MediaType::Photo && EventPhotoVersions::supportsMime($mimeType)) {
                $perceptualHash = EventPhotoVersions::normalizeHash($perceptualHash);
            }

            $media = new Media([
                'user_id' => $user->id,
                'character_id' => $characterId,
                'event_id' => $eventId,
                'ulid' => $ulid,
                'type' => $type,
                'purpose' => $purpose,
                'disk' => $type->disk(),
                'object_key' => $key,
                'thumbnail_key' => $thumbnailKey,
                'display_key' => $displayKey,
                'original_filename' => $filename,
                'mime_type' => $mimeType,
                'perceptual_hash' => $perceptualHash,
                'file_hash' => $fileHash,
                'title' => $title,
                'upload_status' => 'pending',
                'multipart_expected_size_bytes' => $expectedSizeBytes + (int) ($liveClip['size'] ?? 0),
                'live_disk' => $liveKey === null ? null : MediaType::Video->disk(),
                'live_object_key' => $liveKey,
                'live_original_filename' => $liveClip['filename'] ?? null,
                'live_mime_type' => $liveClip['content_type'] ?? null,
                'live_expected_size_bytes' => $liveClip['size'] ?? null,
                'live_content_id' => $liveClip['content_id'] ?? null,
                'audience' => $audience,
                'discoverable' => $discoverable,
                'announce_on_approval' => $announceOnApproval,
            ]);
            if ($purpose === MediaPurpose::Gallery) {
                $media->upload_batch = $uploadBatch;
            }
            if (! $submitted) {
                // Kept as sent, whatever the destination: an EXIF time often
                // has no offset, so it is read in an event's time zone only
                // if Submit sends it there. The folder path is kept for the
                // uploader alone (MediaPresenter::uploaderOnly()).
                $media->forceFill(['submitted_at' => null, 'reported_captured_at' => $capturedAt, 'source_path' => $sourcePath]);
                if ($type === MediaType::Photo && EventPhotoVersions::supportsMime($mimeType)) {
                    $media->forceFill(EventPhotoVersions::metadataAttributes($photoMetadata));
                }
            }
            if ($purpose === MediaPurpose::Event && $type === MediaType::Photo && EventPhotoVersions::supportsMime($mimeType)) {
                $media->forceFill(EventPhotoVersions::metadataAttributes($photoMetadata));
            }
            if ($purpose === MediaPurpose::Event) {
                $media->captured_at = $eventCapturedAt;
            }
            $media->save();

            if ($purpose === MediaPurpose::Gallery && $interestIds !== []) {
                $media->interests()->sync($interestIds);
            }

            if ($purpose === MediaPurpose::Gallery && $submitted) {
                // Remember the selection so the next upload can pre-fill it.
                // A private upload has none yet: Submit remembers it.
                $user->last_media_interest_ids = array_values($interestIds);
                $user->save();
            }

            return $this->signPending($media, $thumbnailSizeBytes, $displaySizeBytes);
        });
    }

    /**
     * Sign the same length-bound keys for a new reservation or an identical
     * retry under the owner and media locks. No signed URL is persisted.
     *
     * @return SignedReservation
     */
    public function signPending(Media $media, ?int $thumbnailSizeBytes, ?int $displaySizeBytes): array
    {
        abort_if($media->trashed() || $media->isReady() || $media->multipart_upload_id !== null, 409);
        $expectedSizeBytes = (int) $media->multipart_expected_size_bytes - (int) $media->live_expected_size_bytes;
        $ttl = (int) config('media.upload_url_ttl', 30);

        // With checksums on, the declared hash is signed into the PUT, so a
        // body that does not hash to it is refused by storage and
        // `file_hash` stays true to the bytes it names. A multipart upload
        // never uses this URL (it presigns each part instead).
        $checksum = config('media.upload_checksums') === true ? $media->file_hash : null;
        $signed = $this->storage->getSignedUploadUrl($media->disk, $media->object_key, $media->mime_type, $expectedSizeBytes, $ttl, $checksum);

        $thumbnailSigned = $media->thumbnail_key !== null
            ? $this->storage->getSignedUploadUrl(
                (string) config('media.thumbnail_disk'),
                $media->thumbnail_key,
                self::THUMBNAIL_MIME,
                (int) $thumbnailSizeBytes,
                $ttl,
            )
            : null;

        // The display copy too: bound to its declared length and JPEG.
        $displaySigned = $media->display_key !== null
            ? $this->storage->getSignedUploadUrl(MediaDerivativeKind::Display->disk(), $media->display_key, self::THUMBNAIL_MIME, (int) $displaySizeBytes, $ttl)
            : null;

        // The clip has its own PUT, bound to its declared length.
        $liveSigned = $media->live_object_key !== null
            ? $this->storage->getSignedUploadUrl((string) $media->live_disk, $media->live_object_key, (string) $media->live_mime_type, (int) $media->live_expected_size_bytes, $ttl)
            : null;

        app(MediaObjectService::class)->signed($media, $ttl);

        return [
            'media' => $media,
            'upload_url' => $signed['url'],
            'upload_headers' => $signed['headers'],
            'thumbnail_upload_url' => $thumbnailSigned['url'] ?? null,
            'thumbnail_upload_headers' => $thumbnailSigned['headers'] ?? null,
            'display_upload_url' => $displaySigned['url'] ?? null,
            'display_upload_headers' => $displaySigned['headers'] ?? null,
            'live_upload_url' => $liveSigned['url'] ?? null,
            'live_upload_headers' => $liveSigned['headers'] ?? null,
        ];
    }

    /**
     * Confirm the client finished uploading: verify the object exists and is
     * within the size limit, record its real size, and mark the record ready —
     * (re)entering admin review. Idempotent for already-ready rows.
     *
     * The real object size is checked here (not just the client-declared size at
     * presign time) so a caller can't claim a small size and PUT a larger file.
     *
     * Storage is read before the locks are taken: each check is a network
     * request, and the locks would make this account's other uploads (and, for
     * a direct Event upload, everyone else's in that Event) wait for them. An
     * outstanding presign could overwrite the object just after completion
     * too, so checking a moment earlier gives nothing away.
     */
    public function completeUpload(Media $media, ?Media $versionOf = null): bool
    {
        // Thumbnails are compared before the locks are taken, not under them.
        $recolouredId = $versionOf === null ? app(EventPhotoVersions::class)->recolouredCandidateId($media) : null;
        $landed = $media->isReady() || $media->trashed() ? null : $this->inspectLanded($media);

        return DB::transaction(function () use ($media, $recolouredId, $versionOf, $landed): bool {
            $this->lockUpload($media, lockEvent: true);

            return $this->completeUploadLocked($media, $recolouredId, $versionOf, $landed);
        });
    }

    /** Everything completion needs to know from storage. Changes nothing. */
    private function inspectLanded(Media $media): LandedUpload
    {
        if (! $this->storage->fileExists($media->disk, $media->object_key)) {
            return new LandedUpload($media, exists: false);
        }
        $size = $this->storage->getFileSize($media->disk, $media->object_key);
        $liveSize = $media->hasLiveClip() ? $this->storage->getFileSize((string) $media->live_disk, (string) $media->live_object_key) : null;
        if ($size !== null && $size > $media->type->maxBytes()) {
            // Refused whatever else landed.
            return new LandedUpload($media, exists: true, size: $size, liveSize: $liveSize);
        }
        $liveClip = $liveSize !== null && $liveSize <= LivePhoto::MAX_CLIP_BYTES ? $this->readLiveClipInfo($media) : null;

        return new LandedUpload(
            $media,
            exists: true,
            size: $size,
            liveSize: $liveSize,
            displayDimensions: $media->type === MediaType::Photo ? $this->landedDisplayDimensions($media) : null,
            heifStill: $media->requiresPhotoPreview() && $this->startsAsHeifStill($media),
            thumbnailSize: $media->thumbnail_key === null ? null : $this->storage->getFileSize((string) config('media.thumbnail_disk'), $media->thumbnail_key),
            liveClip: $liveClip,
            stillContentId: $liveClip === null ? null : $this->readStillContentId($media),
        );
    }

    private function completeUploadLocked(Media $media, ?int $recolouredId, ?Media $versionOf, ?LandedUpload $landed): bool
    {
        // Already completed — don't re-run (and don't reset an existing review).
        if ($media->isReady()) {
            return true;
        }

        if ($media->trashed()) {
            return false;
        }

        // The keys were moved while this waited for the lock: look again. Rare
        // enough (an operator's rekey) to do under it.
        if ($landed === null || ! $landed->matches($media)) {
            $landed = $this->inspectLanded($media);
        }
        if (! $landed->exists) {
            return false;
        }
        $size = $landed->size;

        // Reject an object that exceeds the type's limit: delete it and the row.
        // Drop the thumbnail too — once the row is gone, prune can no longer
        // discover the orphaned thumbnail key.
        $owner = $media->user_id === null ? null : User::withTrashed()->find($media->user_id);
        $withinQuota = ! $owner instanceof User || $this->quota->allows(
            $owner, $size === null ? null : $size + (int) $landed->liveSize, (int) $media->multipart_expected_size_bytes,
        );
        if (! $withinQuota || ($size !== null && $size > $media->type->maxBytes())) {
            $this->abortActiveMultipartUpload($media);

            $media->forceDelete();

            return false;
        }

        // A HEIC original is not viewable in every browser. Its bounded JPEG
        // display copy must land before this upload can enter review.
        if ($media->requiresPhotoPreview() && (! $landed->heifStill || $landed->displayDimensions === null)) {
            return false;
        }
        // Any other photo's display copy is best-effort, like its thumbnail:
        // keep it only when the landed bytes are a JPEG within the limits.
        $this->settleDisplayCopy($media, $landed);

        // The thumbnail is an optional best-effort derivative on its own
        // presigned PUT, so its size is unconstrained at upload time. Keep it
        // only when the client actually landed an object within the thumbnail
        // size limit; a missing or oversized thumbnail is deleted and forgotten
        // (drop the key rather than fail the whole upload).
        if ($media->thumbnail_key !== null) {
            $maxThumbnailBytes = (int) config('media.thumbnail.max_bytes');

            if ($landed->thumbnailSize === null || ($maxThumbnailBytes > 0 && $landed->thumbnailSize > $maxThumbnailBytes)) {
                $media->thumbnail_key = null;
            }
        }

        $this->settleLiveClip($media, $landed);

        $this->abortActiveMultipartUpload($media);

        $media->size_bytes = $size;
        if ($versionOf !== null) {
            // Commit the importer's named group with readiness, before automatic approval.
            if ($media->purpose !== MediaPurpose::Event || $media->type !== MediaType::Photo || $media->user_id === null) {
                throw new \LogicException('Only Event photos can be imported as versions.');
            }
            $target = app(EventPhotoVersions::class)->namedOriginal($media->user_id, $media->event_id, $versionOf->original_filename);
            $root = $target->photo_group_ulid ?? $target->ulid;
            if ($root !== ($versionOf->photo_group_ulid ?? $versionOf->ulid)) {
                throw new \RuntimeException('The original changed during import. Retry the file.');
            }
            $media->photo_group_ulid = $root;
        }
        $media->upload_status = 'ready';
        $media->multipart_upload_id = null;
        $media->multipart_part_size_bytes = null;
        $media->multipart_expected_size_bytes = null;
        $media->multipart_max_part_number = null;
        $media->multipart_initiated_at = null;
        $media->reviewed_object_key = null;
        $media->reviewed_thumbnail_key = null;
        $media->reviewed_display_key = null;
        $media->hls_content_id = null;
        $media->hls_checked_at = null;
        $media->live_reviewed_object_key = null;
        $media->live_hls_content_id = null;
        $media->live_hls_checked_at = null;
        // Review only begins once the content actually exists; reset any prior
        // state so an approval made before the upload landed cannot carry over.
        $media->moderation_status = ModerationStatus::Pending;
        $media->moderated_by_user_id = null;
        $media->moderated_at = null;
        $media->moderation_notes = null;
        $media->save();

        // Count the first transition to ready under the upload lock. A retry
        // of either completion endpoint returns above without counting twice.
        if ($media->upload_batch !== null && $media->user_id !== null) {
            app(UploadReminders::class)->completedFile($media->user_id, $media->upload_batch);
        }

        if ($media->purpose === MediaPurpose::Chat) {
            // Seal the photo before delivery. No public audience or review queue.
            abort_unless(app(MediaModerationService::class)->approve($media, null), 503);

            return true;
        }

        $exemption = $this->reviewExemption($media, $owner);
        if ($exemption !== null) {
            try {
                // Use the ordinary immutable reviewed-copy path. A storage or
                // database failure must leave a completed upload awaiting review.
                DB::transaction(fn (): bool => app(MediaModerationService::class)->approve(
                    $media, null, 'Automatically approved: administrator enabled '.$exemption.' approval exemption.',
                ));
            } catch (\Throwable $exception) {
                $media->refresh();
                report($exception);
            }
        }

        app(EventPhotoVersions::class)->groupCompletedPhoto($media, $recolouredId);

        // A Live clip is reviewed (and transcoded) from its own review copy.
        if (($media->type->isVideo() || $media->hasLiveClip()) && $media->isPendingReview()) {
            $this->queueReviewCopy($media);
        }

        return true;
    }

    /**
     * Keep a Live clip only when it is what the browser said it was: a short
     * movie whose content identifier, where either half has one, matches the
     * still's. Anything else is deleted and the item completes as a plain
     * photo; the still itself was valid. The caller saves.
     */
    private function settleLiveClip(Media $media, LandedUpload $landed): void
    {
        if (! $media->hasLiveClip()) {
            return;
        }
        $info = $landed->liveClip;
        $clipId = $info['content_id'] ?? null;
        $claimed = $media->live_content_id;
        $stillId = $landed->stillContentId;
        $ids = array_values(array_unique(array_filter([$claimed, $clipId, $stillId])));
        // Every identifier present must agree, and a claimed one must be
        // carried by at least one half: a name-matched pair often has it on
        // the still only, and the browser claims whichever half carried it.
        $verified = $info !== null && LivePhoto::isShortEnough($info['duration_seconds'])
            && count($ids) <= 1 && ($claimed === null || in_array($claimed, [$clipId, $stillId], true));

        if (! $verified) {
            Log::info('Live clip refused at upload completion.', ['media_id' => $media->id, 'reason' => $info === null ? 'unreadable' : (count($ids) > 1 ? 'identifier' : 'duration')]);
            $media->forceFill([
                'live_disk' => null, 'live_object_key' => null, 'live_original_filename' => null, 'live_mime_type' => null,
                'live_size_bytes' => null, 'live_expected_size_bytes' => null, 'live_duration_ms' => null, 'live_content_id' => null,
            ]);

            return;
        }

        // Best effort: without the marker the original is merely transcoded too.
        try {
            app(TranscodeExclusionService::class)->excludeLiveOriginal($media);
        } catch (\Throwable $exception) {
            report($exception);
        }
        $media->live_size_bytes = $landed->liveSize;
        $media->live_expected_size_bytes = null;
        $media->live_duration_ms = (int) round($info['duration_seconds'] * 1000);
        $media->live_content_id = $ids[0] ?? null;
    }

    /** @return array{content_id: ?string, duration_seconds: ?float}|null */
    private function readLiveClipInfo(Media $media): ?array
    {
        $stream = $this->storage->readStream((string) $media->live_disk, (string) $media->live_object_key);
        if (! is_resource($stream)) {
            return null;
        }
        try {
            // Do not trust HEAD alone: an outstanding presign may overwrite it.
            $bytes = stream_get_contents($stream, LivePhoto::MAX_CLIP_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) > LivePhoto::MAX_CLIP_BYTES) {
            return null;
        }

        return LivePhoto::clipInfo(static fn (int $offset, int $length): string => substr($bytes, $offset, $length), strlen($bytes));
    }

    private function readStillContentId(Media $media): ?string
    {
        $stream = $this->storage->readStream($media->disk, $media->object_key);
        if (! is_resource($stream)) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, LivePhoto::STILL_SCAN_BYTES);
        } finally {
            fclose($stream);
        }

        return $bytes === false ? null : LivePhoto::stillContentId($bytes);
    }

    /**
     * Which administrator exemption, if any, lets this finished upload skip
     * review: Event uploads have their own, separate from the one for the
     * account's profile, gallery and Library uploads. Both need a verified
     * email, as granting either assumes a reachable, accountable person.
     */
    private function reviewExemption(Media $media, ?User $owner): ?string
    {
        if (! $owner instanceof User || ! $owner->hasVerifiedEmail()) {
            return null;
        }

        if ($media->purpose === MediaPurpose::Event) {
            return $owner->event_uploads_auto_approved && app(EventAccess::class)->canView($owner, $media->event)
                ? 'Event upload'
                : null;
        }

        return $owner->uploads_auto_approved ? 'upload' : null;
    }

    /**
     * Approve a ready, pending upload whose owner is exempt from review for
     * its current purpose, as completion would have. Submit calls it after
     * its transaction commits for an upload that became Event media, so the
     * reviewed-copy storage work never runs inside that transaction. A
     * failure leaves the upload awaiting review.
     */
    public function approveIfReviewExempt(int $mediaId): void
    {
        try {
            DB::transaction(function () use ($mediaId): void {
                // Account first, then the row, as every upload mutation locks.
                $ownerId = Media::query()->whereKey($mediaId)->value('user_id');
                if ($ownerId !== null) {
                    $this->quota->lockId((int) $ownerId);
                }
                $media = Media::query()->whereKey($mediaId)->lockForUpdate()->first();
                if (! $media instanceof Media || ! $media->isReady() || ! $media->isPendingReview()) {
                    return;
                }
                $owner = $media->user_id === null ? null : User::query()->find($media->user_id);
                $exemption = $this->reviewExemption($media, $owner);
                if ($exemption !== null) {
                    app(MediaModerationService::class)->approve(
                        $media, null, 'Automatically approved: administrator enabled '.$exemption.' approval exemption.',
                    );
                }
            });
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Whether the owner's administrator exemption for this upload's purpose
     * covers it: Submit keeps an automatic approval only when it does.
     */
    public function hasReviewExemption(Media $media, User $owner): bool
    {
        return $this->reviewExemption($media, $owner) !== null;
    }

    /**
     * A video is reviewed from its review copy, so make it now rather than
     * wait for the scheduled run. After commit: the job locks the row this
     * transaction holds. A queue failure must not fail the upload; the
     * scheduled media:prepare-videos-for-review run makes the copy instead.
     */
    private function queueReviewCopy(Media $media): void
    {
        $id = $media->id;
        DB::afterCommit(function () use ($id): void {
            try {
                if (config('queue.default') !== 'sync') {
                    PrepareVideoForReview::dispatch($id);

                    return;
                }
                // With the sync driver a plain dispatch would copy the video
                // inside the request; run it after the response instead. Laravel
                // has run its deferred callbacks by then, so run the job's own.
                PrepareVideoForReview::dispatchAfterResponse($id);
                app()->terminating(static fn () => app(DeferredCallbackCollection::class)->invoke());
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * @return array{upload_id: string, part_size_bytes: int, max_part_number: int, expires_in_minutes: int}|null
     */
    public function initMultipartUpload(Media $media): ?array
    {
        return DB::transaction(function () use ($media): ?array {
            $this->lockUpload($media);

            return $this->initMultipartUploadLocked($media);
        });
    }

    private function initMultipartUploadLocked(Media $media): ?array
    {
        if ($media->trashed() || $media->isReady() || $media->multipart_expected_size_bytes === null) {
            return null;
        }

        if ($media->multipart_upload_id !== null) {
            $this->storage->abortMultipartUpload($media->disk, $media->object_key, $media->multipart_upload_id);
            $media->multipart_upload_id = null;
            $media->multipart_part_size_bytes = null;
            $media->multipart_max_part_number = null;
            $media->multipart_initiated_at = null;
            $media->save();
        }

        $uploadId = $this->storage->createMultipartUpload($media->disk, $media->object_key, $media->mime_type);
        $partSize = $this->multipartPartSizeBytes();
        $maxPartNumber = (int) ceil($media->multipart_expected_size_bytes / $partSize);

        if ($maxPartNumber < 1 || $maxPartNumber > (int) config('media.multipart.max_parts', 10000)) {
            $this->storage->abortMultipartUpload($media->disk, $media->object_key, $uploadId);

            return null;
        }

        $media->multipart_upload_id = $uploadId;
        $media->multipart_part_size_bytes = $partSize;
        $media->multipart_max_part_number = $maxPartNumber;
        $media->multipart_initiated_at = now();
        $media->save();

        return [
            'upload_id' => $uploadId,
            'part_size_bytes' => $partSize,
            'max_part_number' => $maxPartNumber,
            'expires_in_minutes' => (int) config('media.multipart.url_ttl', 30),
        ];
    }

    /**
     * @param  list<int>  $partNumbers
     * @param  array<int, int>  $partSizes
     * @return list<array{part_number: int, url: string, headers: array<string, string>}>|null
     */
    public function signedMultipartPartUrls(Media $media, string $uploadId, array $partNumbers, array $partSizes): ?array
    {
        if ($media->multipart_upload_id !== $uploadId || $media->isReady()) {
            return null;
        }

        // Part-number ceiling: bound by the server-tracked count derived from the
        // client's declared size (tighter than, and supersedes, the per-type max).
        // Per-part size: must be present and within the session's part size so a
        // signed URL can't be reused to push an oversized part.
        $maxPartNumber = $media->multipart_max_part_number;
        $partSizeBytes = $media->multipart_part_size_bytes ?? $this->multipartPartSizeBytes();
        $uniquePartNumbers = collect($partNumbers)->unique()->sort()->values();

        if ($maxPartNumber === null || $uniquePartNumbers->contains(fn (int $partNumber): bool => $partNumber > $maxPartNumber
            || ! isset($partSizes[$partNumber])
            || $partSizes[$partNumber] < 1
            || $partSizes[$partNumber] > $partSizeBytes)) {
            return null;
        }

        $ttl = (int) config('media.multipart.url_ttl', 30);

        $urls = $uniquePartNumbers
            ->map(function (int $partNumber) use ($media, $uploadId, $partSizes, $ttl): array {
                $signed = $this->storage->getSignedMultipartUploadPartUrl(
                    $media->disk,
                    $media->object_key,
                    $uploadId,
                    $partNumber,
                    $partSizes[$partNumber],
                    $ttl,
                );

                return [
                    'part_number' => $partNumber,
                    'url' => $signed['url'],
                    'headers' => $signed['headers'],
                ];
            })
            ->values()
            ->all();
        DB::transaction(fn () => app(MediaObjectService::class)->signed($media, $ttl, originalOnly: true));

        return $urls;
    }

    /**
     * @param  list<array{part_number: int, etag: string}>  $parts
     */
    public function completeMultipartUpload(Media $media, string $uploadId, array $parts): bool
    {
        return DB::transaction(function () use ($media, $uploadId, $parts): bool {
            $this->lockUpload($media, lockEvent: true);

            return $this->completeMultipartUploadLocked($media, $uploadId, $parts);
        });
    }

    private function completeMultipartUploadLocked(Media $media, string $uploadId, array $parts): bool
    {
        // A response can be lost after storage consumes the multipart id.
        // The owner is authorized and the row is locked, as for direct completion.
        if (! $media->trashed() && $media->isReady()) {
            return true;
        }
        if ($media->trashed() || $media->multipart_upload_id !== $uploadId || $parts === []) {
            return false;
        }

        $maxPartNumber = $media->multipart_max_part_number;
        if ($maxPartNumber === null || collect($parts)->contains(fn (array $part): bool => $part['part_number'] > $maxPartNumber)) {
            return false;
        }

        $this->storage->completeMultipartUpload($media->disk, $media->object_key, $uploadId, $parts);
        $media->refresh();
        $media->multipart_upload_id = null;
        $media->multipart_part_size_bytes = null;
        $media->multipart_max_part_number = null;
        $media->multipart_initiated_at = null;
        $media->save();

        return $this->completeUpload($media->refresh());
    }

    public function abortMultipartUpload(Media $media, string $uploadId): bool
    {
        return DB::transaction(function () use ($media, $uploadId): bool {
            $this->lockUpload($media);

            return $this->abortMultipartUploadLocked($media, $uploadId);
        });
    }

    private function abortMultipartUploadLocked(Media $media, string $uploadId): bool
    {
        if ($media->multipart_upload_id !== $uploadId) {
            return false;
        }

        try {
            $this->storage->abortMultipartUpload($media->disk, $media->object_key, $uploadId);
        } finally {
            $media->multipart_upload_id = null;
            $media->multipart_part_size_bytes = null;
            // The original direct PUT remains valid after a multipart abort.
            $media->multipart_max_part_number = null;
            $media->multipart_initiated_at = null;
            $media->save();
        }

        return true;
    }

    public function cancelPendingUpload(User $user, Media $media): bool
    {
        return DB::transaction(function () use ($user, $media): bool {
            $this->quota->lock($user);
            $this->lockUpload($media);
            abort_unless($media->user_id === $user->id
                && ($media->supportsMultipartUpload() || $media->purpose === MediaPurpose::ProfilePicture), 404, __('Not found.'));
            if ($media->isReady()) {
                return false;
            }

            $this->abortActiveMultipartUpload($media);
            $user->libraryItems()->where('media_id', $media->id)->delete();
            $media->forceFill([
                'multipart_upload_id' => null,
                'multipart_part_size_bytes' => null,
                // Keep the reservation until pruning removes any late objects.
                'multipart_max_part_number' => null,
                'multipart_initiated_at' => null,
            ])->save();
            // Retain the row so prune can remove objects from a late presigned
            // PUT; no completion may make this canceled upload ready.
            if (! $media->trashed()) {
                $media->delete();
            }

            return true;
        });
    }

    private function lockUpload(Media $media, bool $lockEvent = false): void
    {
        // A locking read must precede any consistent read, otherwise MariaDB
        // could retain a usage snapshot from before a concurrent upload.
        if ($media->user_id !== null) {
            $this->quota->lockId($media->user_id);
        }
        if ($lockEvent && $media->purpose === MediaPurpose::Event && $media->type === MediaType::Photo
            && EventPhotoVersions::supportsMime($media->mime_type) && $media->event_id !== null) {
            // Serialize grouping before the first consistent Media read. No
            // older candidate media row is locked or modified while grouping.
            Event::query()->whereKey($media->event_id)->lockForUpdate()->firstOrFail();
        }
        Media::withTrashed()->whereKey($media->id)->lockForUpdate()->firstOrFail();
        $media->refresh();
    }

    private function abortActiveMultipartUpload(Media $media): void
    {
        if ($media->multipart_upload_id === null) {
            return;
        }

        $this->storage->abortMultipartUpload($media->disk, $media->object_key, $media->multipart_upload_id);
    }

    private function startsAsHeifStill(Media $media): bool
    {
        $source = $this->storage->readStream($media->disk, $media->object_key);
        if (! is_resource($source)) {
            return false;
        }
        try {
            $header = fread($source, 4096);
        } finally {
            fclose($source);
        }

        return $header !== false && HeifPhoto::hasStillImageBrand($header);
    }

    /**
     * Keep a photo's display copy only when it landed as a JPEG of at most
     * DISPLAY_MAX_EDGE pixels and the size limit, recording its dimensions;
     * otherwise delete it and forget the key, and viewers show the original.
     * A HEIC/HEIF photo without one was already refused. The caller saves.
     */
    private function settleDisplayCopy(Media $media, LandedUpload $landed): void
    {
        if ($media->display_key === null) {
            return;
        }
        $dimensions = $landed->displayDimensions;
        if ($dimensions === null) {
            $media->display_key = null;
            $media->display_width = null;
            $media->display_height = null;

            return;
        }
        $media->display_width = $dimensions[0];
        $media->display_height = $dimensions[1];
    }

    /**
     * Width and height of the landed display copy, read from its bytes, or
     * null when it is missing, empty, too large, not a JPEG or larger than
     * DISPLAY_MAX_EDGE on its longest edge.
     *
     * @return array{0: int, 1: int}|null
     */
    private function landedDisplayDimensions(Media $media): ?array
    {
        $disk = MediaDerivativeKind::Display->disk();
        $limit = MediaDerivativeKind::Display->maxBytes();
        if ($media->display_key === null || $limit < 1) {
            return null;
        }
        $stream = $this->storage->readStream($disk, $media->display_key);
        if (! is_resource($stream)) {
            return null;
        }
        try {
            // Do not trust HEAD alone: an outstanding presign may overwrite it.
            $bytes = stream_get_contents($stream, $limit + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || $bytes === '' || strlen($bytes) > $limit || ! HeifPhoto::isJpegPreview($bytes)) {
            return null;
        }
        $image = @getimagesizefromstring($bytes);

        return $image === false ? null : [(int) $image[0], (int) $image[1]];
    }

    /**
     * The key's extension comes from the validated MIME type, never the
     * client's filename. The transcoder and the image-hashing worker only scan
     * keys with an extension they recognise, so a JPEG named `photo.jfif` or
     * `pic.jpg_large` would otherwise be stored where neither ever looks: no
     * stream, no PDQ hash, and no error anywhere. The original filename is kept
     * on the row for downloads.
     */
    private function extensionFor(string $filename, string $mimeType): string
    {
        $canonical = self::EXTENSION_BY_MIME[strtolower(trim($mimeType))] ?? null;
        if ($canonical !== null) {
            return $canonical;
        }

        // Unreachable for an allowed type (each has a mapping above); kept so
        // a type added to config without one still gets a stable key.
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?? '';

        return $ext !== '' ? $ext : 'bin';
    }

    private function multipartPartSizeBytes(): int
    {
        return max(5 * 1024 * 1024, (int) config('media.multipart.part_size_bytes', 16 * 1024 * 1024));
    }
}
