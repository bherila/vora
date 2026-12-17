<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeIssue;
use App\Enums\MediaDerivativeKind;
use App\Exceptions\MediaDerivativeRebuildRefused;
use App\Models\Media;
use App\Models\MediaDerivativeRebuild;
use App\Models\User;
use App\Services\FileStorageService;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rebuilds a media derivative from the administrator's browser
 * (docs/media/thumbnail-rebuild.md):
 *
 * 1. start(): checks the media may be rebuilt, picks a new opaque key and
 *    records the state it was started against;
 * 2. the browser reads the source through sourceKey()'s authorized route,
 *    builds the JPEG with the upload code, and asks presign() for a PUT bound
 *    to its exact length;
 * 3. complete(): reads the landed bytes back (JPEG, size, dimensions), makes
 *    the immutable reviewed copy for approved media, and swaps the keys under
 *    the media row's lock only if nothing changed since start. Old objects are
 *    deleted after the commit; a refused completion deletes what it uploaded.
 *
 * Perceptual hashes are never touched: they describe the original.
 */
final class MediaDerivativeRebuildService
{
    public function __construct(
        private readonly FileStorageService $storage,
        private readonly MediaDerivativeScanner $scanner,
    ) {}

    public function start(User $admin, Media $media, MediaDerivativeKind $kind): MediaDerivativeRebuild
    {
        $blocked = $this->scanner->blockedReason($kind, $media);
        if ($blocked !== null) {
            throw new MediaDerivativeRebuildRefused($blocked);
        }
        $issues = $this->scanner->issues($kind, $media);
        $ulid = (string) Str::ulid();

        return DB::transaction(function () use ($media, $admin, $kind, $ulid, $issues): MediaDerivativeRebuild {
            $media = Media::query()->lockForUpdate()->findOrFail($media->id);
            $blocked = $this->scanner->blockedReason($kind, $media);
            if ($blocked !== null) {
                throw new MediaDerivativeRebuildRefused($blocked);
            }
            $rebuild = MediaDerivativeRebuild::query()->create([
                'ulid' => $ulid,
                'media_id' => $media->id,
                'user_id' => $admin->id,
                'kind' => $kind,
                'disk' => $kind->disk(),
                'object_key' => $kind->workingKey($media, Str::lower($ulid)),
                // Approved media is rebuilt from its reviewed original: what was approved.
                'source_key' => $media->playbackObjectKey(),
                'expected_working_key' => $media->getAttribute($kind->workingColumn()),
                'expected_reviewed_key' => $media->getAttribute($kind->reviewedColumn()),
                'expected_moderation_status' => $media->moderation_status->value,
                'issues' => $issues === null ? null : array_map(static fn (MediaDerivativeIssue $issue): string => $issue->value, $issues),
                'status' => MediaDerivativeRebuild::STATUS_STARTED,
            ]);
            app(MediaObjectService::class)->pinRebuild($rebuild);

            return $rebuild;
        });
    }

    /**
     * The media the rebuild may still read its source from, or null when the
     * rebuild is closed or the media moved on (another source, review state,
     * deletion), so the browser never builds from bytes that will be refused.
     */
    public function sourceMedia(MediaDerivativeRebuild $rebuild): ?Media
    {
        $media = $rebuild->media;
        if (! $rebuild->isOpen() || ! $media instanceof Media) {
            return null;
        }

        return $this->stillCurrent($rebuild, $media) ? $media : null;
    }

    /**
     * Sign the PUT for the derivative the browser built, bound to its exact
     * length and type. The key is the rebuild's own, used by nothing yet.
     *
     * @return array{url: string, headers: array<string, string>}
     */
    public function presign(MediaDerivativeRebuild $rebuild, int $sizeBytes): array
    {
        $media = $rebuild->media;
        if (! $rebuild->isOpen()) {
            throw new MediaDerivativeRebuildRefused('closed');
        }
        if (! $media instanceof Media || ! $this->stillCurrent($rebuild, $media)) {
            $this->refuse($rebuild, 'stale');
        }
        if ($sizeBytes < 1 || $sizeBytes > $rebuild->kind->maxBytes()) {
            $this->refuse($rebuild, 'too_large');
        }

        return DB::transaction(function () use ($rebuild, $sizeBytes): array {
            $rebuild = MediaDerivativeRebuild::lockForUpdate()->findOrFail($rebuild->id);
            if (! $rebuild->isOpen()) {
                throw new MediaDerivativeRebuildRefused('closed');
            }
            $signed = $this->storage->getSignedUploadUrl(
                $rebuild->disk,
                $rebuild->object_key,
                MediaDerivativeKind::CONTENT_TYPE,
                $sizeBytes,
                (int) config('media.upload_url_ttl', 30),
            );
            $rebuild->forceFill(['status' => MediaDerivativeRebuild::STATUS_UPLOADING, 'size_bytes' => $sizeBytes])->save();

            app(MediaObjectService::class)->pinRebuild($rebuild, signed: true);

            return $signed;
        });
    }

    /**
     * Verify the uploaded derivative and swap it in. Throws a refusal (and
     * removes what this rebuild stored) when it is invalid or stale.
     */
    public function complete(Request $request, User $admin, MediaDerivativeRebuild $rebuild): Media
    {
        if ($rebuild->status === MediaDerivativeRebuild::STATUS_COMPLETED && $rebuild->media instanceof Media) {
            return $rebuild->media;
        }
        if ($rebuild->status !== MediaDerivativeRebuild::STATUS_UPLOADING) {
            throw new MediaDerivativeRebuildRefused($rebuild->status === MediaDerivativeRebuild::STATUS_STARTED ? 'not_uploaded' : 'closed');
        }
        $media = $rebuild->media;
        if (! $media instanceof Media || ! $this->stillCurrent($rebuild, $media)) {
            $this->refuse($rebuild, 'stale');
        }

        $kind = $rebuild->kind;
        $bytes = $this->readBounded($rebuild->disk, $rebuild->object_key, $kind->maxBytes());
        $error = $this->inspect($kind, $media, $rebuild, $bytes);
        if ($error !== null) {
            $this->refuse($rebuild, $error);
        }

        // Approved media serves an immutable copy that no signed URL can
        // overwrite, made server-side, as approval makes it. Unreviewed media
        // never gets one here: approval copies the working derivative later.
        $reviewedKey = null;
        if ($media->isApprovedContent()) {
            $reviewedKey = $kind->reviewedKey($media, Str::lower($rebuild->ulid));
            DB::transaction(function () use ($rebuild, $reviewedKey): void {
                $locked = MediaDerivativeRebuild::lockForUpdate()->findOrFail($rebuild->id);
                if (! $locked->isOpen()) {
                    throw new MediaDerivativeRebuildRefused('closed');
                }
                $locked->forceFill(['reviewed_key' => $reviewedKey])->save();
                app(MediaObjectService::class)->pinRebuild($locked);
            });
        }

        $dimensions = @getimagesizefromstring((string) $bytes);
        $outcome = DB::transaction(function () use ($request, $admin, $rebuild, $kind, $reviewedKey, $dimensions, $bytes): array {
            $locked = MediaDerivativeRebuild::query()->whereKey($rebuild->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === MediaDerivativeRebuild::STATUS_COMPLETED) {
                return ['completed' => true];
            }
            if ($locked->status !== MediaDerivativeRebuild::STATUS_UPLOADING) {
                return ['error' => 'closed'];
            }
            $media = Media::withTrashed()->whereKey($locked->media_id)->lockForUpdate()->first();
            if (! $media instanceof Media || ! $this->stillCurrent($locked, $media)) {
                return ['error' => 'stale'];
            }

            // The destination pin was committed before storage work. Serialize
            // copying and publishing so prune or a second completion cannot
            // release or overwrite the reviewed object between the two.
            if ($reviewedKey !== null) {
                $copied = $this->storage->copyFile($rebuild->disk, $rebuild->object_key, $rebuild->disk, $reviewedKey, MediaDerivativeKind::CONTENT_TYPE);
                $copy = $copied ? $this->readBounded($rebuild->disk, $reviewedKey, $kind->maxBytes()) : null;
                // The copy must be the bytes just checked, not a later overwrite.
                if ($copy === null || ! hash_equals(hash('sha256', (string) $bytes), hash('sha256', $copy))) {
                    return ['error' => 'copy_failed'];
                }
            }

            $media->forceFill([
                $kind->workingColumn() => $locked->object_key,
                $kind->reviewedColumn() => $reviewedKey,
            ]);
            if ($kind === MediaDerivativeKind::Display && $dimensions !== false) {
                $media->forceFill(['display_width' => $dimensions[0], 'display_height' => $dimensions[1]]);
            }
            // Quietly: a new derivative changes nothing an observer publishes.
            $media->saveQuietly();
            $locked->forceFill([
                'status' => MediaDerivativeRebuild::STATUS_COMPLETED,
                'completed_at' => now(),
            ])->save();
            app(MediaObjectService::class)->releaseRebuild($locked->id);
            $this->audit($request, $admin, $media, $locked, $reviewedKey !== null);

            return ['completed' => true];
        });

        if (isset($outcome['error'])) {
            $this->refuse($rebuild, $outcome['error']);
        }

        return $media->refresh();
    }

    /**
     * Close rebuilds started before $before and never completed, deleting the
     * object each uploaded (`media:prune-orphans`, with its --hours cutoff,
     * well past any upload URL's lifetime). Returns how many were closed.
     */
    public function pruneAbandoned(\DateTimeInterface $before, bool $dryRun = false): int
    {
        $closed = 0;
        MediaDerivativeRebuild::query()
            ->whereIn('status', MediaDerivativeRebuild::OPEN_STATUSES)
            ->where('created_at', '<', $before)
            ->lazyById(200)
            ->each(function (MediaDerivativeRebuild $rebuild) use ($dryRun, &$closed): void {
                if (! $dryRun) {
                    $this->close($rebuild, 'abandoned');
                }
                $closed++;
            });

        return $closed;
    }

    /**
     * Whether the media is still in the state the rebuild started from: same
     * derivative keys, same source, same review state, and still rebuildable.
     */
    private function stillCurrent(MediaDerivativeRebuild $rebuild, Media $media): bool
    {
        $kind = $rebuild->kind;

        return $this->scanner->blockedReason($kind, $media) === null
            && $media->moderation_status->value === $rebuild->expected_moderation_status
            && $media->playbackObjectKey() === $rebuild->source_key
            && $media->getAttribute($kind->workingColumn()) === $rebuild->expected_working_key
            && $media->getAttribute($kind->reviewedColumn()) === $rebuild->expected_reviewed_key;
    }

    /** Null when the bytes are an acceptable derivative, else an error code. */
    private function inspect(MediaDerivativeKind $kind, Media $media, MediaDerivativeRebuild $rebuild, ?string $bytes): ?string
    {
        if ($bytes === null) {
            return 'upload_missing';
        }
        $size = strlen($bytes);
        if ($size < 1) {
            return 'upload_missing';
        }
        if ($size > $kind->maxBytes()) {
            return 'too_large';
        }
        if ($rebuild->size_bytes !== null && $size !== $rebuild->size_bytes) {
            return 'size_mismatch';
        }
        $image = @getimagesizefromstring($bytes);
        if ($image === false || $image[2] !== IMAGETYPE_JPEG || $image[0] < 1 || $image[1] < 1) {
            return 'not_jpeg';
        }
        if (max($image[0], $image[1]) > $kind->maxEdge($media)) {
            return 'too_large_dimensions';
        }

        return null;
    }

    /** At most $limit + 1 bytes, so an oversized object is never read whole. */
    private function readBounded(string $disk, string $key, int $limit): ?string
    {
        $stream = $this->storage->readStream($disk, $key);
        if (! is_resource($stream)) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, max(1, $limit) + 1);
        } finally {
            fclose($stream);
        }

        return $bytes === false ? null : $bytes;
    }

    /** Close the rebuild as failed, delete what it stored, and refuse. */
    private function refuse(MediaDerivativeRebuild $rebuild, string $error): never
    {
        $this->close($rebuild, $error);

        throw new MediaDerivativeRebuildRefused($error);
    }

    /**
     * Close a rebuild as failed and delete what it stored, unless it already
     * completed or closed (then its objects are in use or already gone).
     */
    private function close(MediaDerivativeRebuild $rebuild, string $error): void
    {
        DB::transaction(function () use ($rebuild, $error): void {
            $closed = MediaDerivativeRebuild::query()
                ->whereKey($rebuild->id)
                ->whereIn('status', MediaDerivativeRebuild::OPEN_STATUSES)
                ->update(['status' => MediaDerivativeRebuild::STATUS_FAILED, 'error' => $error, 'updated_at' => now()]);
            if ($closed > 0) {
                app(MediaObjectService::class)->releaseRebuild($rebuild->id);
            }
        });
    }

    private function audit(Request $request, User $admin, Media $media, MediaDerivativeRebuild $rebuild, bool $reviewedCopy): void
    {
        AuthAuditLog::query()->create([
            'user_id' => $admin->id,
            'acting_user_id' => $admin->id,
            'email' => $admin->email,
            'event' => 'media_derivative_rebuilt',
            'auth_method' => 'admin',
            'succeeded' => true,
            'ip_address' => ClientIp::resolve($request),
            'user_agent' => $request->userAgent(),
            'metadata' => [
                'media_ulid' => $media->ulid,
                'media_id' => $media->id,
                'owner_user_id' => $media->user_id,
                'kind' => $rebuild->kind->value,
                'issues' => $rebuild->issues ?? [],
                'moderation_status' => $media->moderation_status->value,
                'reviewed_copy' => $reviewedCopy,
                'rebuild' => $rebuild->ulid,
            ],
        ]);
    }
}
