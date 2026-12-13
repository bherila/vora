<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeIssue;
use App\Enums\MediaDerivativeKind;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\FileStorageService;

/**
 * Finds media whose derivative (the thumbnail, or a photo's display copy) is
 * missing or bad, for the admin rebuild tool and `media:thumbnails:check`
 * (docs/media/thumbnail-rebuild.md). Read-only.
 *
 * Rows are examined in id order after a cursor, at most MAX_BATCH per call,
 * and each stored key costs one HEAD (two when the object is absent, to tell a
 * missing object from a storage error), so a call's storage work is bounded.
 */
final class MediaDerivativeScanner
{
    public const DEFAULT_BATCH = 50;

    public const MAX_BATCH = 200;

    public function __construct(private readonly FileStorageService $storage) {}

    /**
     * @return array{candidates: list<array<string, mixed>>, scanned: int, unchecked: int, next_cursor: ?int}
     */
    public function scan(MediaDerivativeKind $kind, ?int $after, int $limit, ?MediaType $type = null): array
    {
        $limit = max(1, min(self::MAX_BATCH, $limit));
        $rows = Media::query()
            ->with('user:id,name,email')
            ->where('upload_status', 'ready')
            // Rejected media is never shown, and a rebuild must not touch it.
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->when($type !== null, fn ($query) => $query->where('type', $type?->value))
            // Only photos have display copies.
            ->when($kind === MediaDerivativeKind::Display, fn ($query) => $query->where('type', MediaType::Photo->value))
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $candidates = [];
        $unchecked = 0;
        foreach ($rows as $media) {
            $issues = $this->issues($kind, $media);
            if ($issues === null) {
                $unchecked++;

                continue;
            }
            if ($issues !== []) {
                $candidates[] = $this->present($kind, $media, $issues);
            }
        }

        return [
            'candidates' => $candidates,
            'scanned' => $rows->count(),
            'unchecked' => $unchecked,
            'next_cursor' => $rows->count() === $limit ? (int) $rows->last()?->id : null,
        ];
    }

    /**
     * What is wrong with the media's derivative, or null when storage could
     * not be read (the row is reported as unchecked, never as missing).
     *
     * @return list<MediaDerivativeIssue>|null
     */
    public function issues(MediaDerivativeKind $kind, Media $media): ?array
    {
        $working = $media->getAttribute($kind->workingColumn());
        $reviewed = $media->getAttribute($kind->reviewedColumn());
        $preview = $media->requiresPhotoPreview();
        $issues = [];

        if (! is_string($working)) {
            // A small photo has no display copy by design.
            if ($kind->expects($media)) {
                $issues[] = $preview && $kind === MediaDerivativeKind::Display ? MediaDerivativeIssue::PreviewMissing : MediaDerivativeIssue::Missing;
            }
        } else {
            $issue = $this->objectIssue($kind, $working);
            if ($issue === false) {
                return null;
            }
            if ($issue !== null) {
                $issues[] = $preview && $kind === MediaDerivativeKind::Display && $issue === MediaDerivativeIssue::ObjectMissing ? MediaDerivativeIssue::PreviewMissing : $issue;
            }
        }

        if (is_string($reviewed)) {
            $issue = $this->objectIssue($kind, $reviewed);
            if ($issue === false) {
                return null;
            }
            if ($issue !== null) {
                $issues[] = $issue;
            }
        } elseif ($media->isApprovedContent() && is_string($working)) {
            $issues[] = MediaDerivativeIssue::ReviewedCopyMissing;
        }

        return array_values(array_unique($issues, SORT_REGULAR));
    }

    /**
     * Why the browser tool may not rebuild this media's derivative, or null
     * when it may. Shared by the list and the rebuild endpoints.
     */
    public function blockedReason(MediaDerivativeKind $kind, Media $media): ?string
    {
        $working = $media->getAttribute($kind->workingColumn());
        $reviewed = $media->getAttribute($kind->reviewedColumn());

        return match (true) {
            $media->trashed() || ! $media->isReady() => 'unavailable',
            $media->isRejected() => 'rejected',
            // A poster an owner chose from a moment is never replaced.
            MediaObjectKeys::isChosenPoster(is_string($working) ? $working : null),
            MediaObjectKeys::isChosenPoster(is_string($reviewed) ? $reviewed : null) => 'chosen_poster',
            $kind->browserMethod($media) === null => $kind === MediaDerivativeKind::Display ? 'not_applicable' : 'needs_transcoder',
            // A GIF keeps its animation; a small photo is shown as it is.
            ! is_string($working) && ! $kind->expects($media) => 'not_needed',
            // A snapshot made before review is what approval publishes; only
            // review may replace it.
            $media->isPendingReview() && is_string($reviewed) => 'review_snapshot',
            default => null,
        };
    }

    /**
     * @param  list<MediaDerivativeIssue>  $issues
     * @return array<string, mixed>
     */
    public function present(MediaDerivativeKind $kind, Media $media, array $issues): array
    {
        $blocked = $this->blockedReason($kind, $media);

        return [
            'id' => $media->id,
            'ulid' => $media->ulid,
            'type' => $media->type->value,
            'purpose' => $media->purpose?->value,
            'mime_type' => $media->mime_type,
            'title' => $media->title,
            'original_filename' => $media->original_filename,
            'moderation_status' => $media->moderation_status?->value,
            'created_at' => $media->created_at?->toIso8601String(),
            'issues' => array_map(static fn (MediaDerivativeIssue $issue): string => $issue->value, $issues),
            'rebuildable' => $blocked === null,
            'blocked_reason' => $blocked,
            // Administrators see the account behind every item, personas included.
            'user' => [
                'id' => $media->user_id,
                'name' => $media->user?->name,
                'email' => $media->user?->email,
            ],
            'character_id' => $media->character_id,
        ];
    }

    /**
     * Null when the object is fine, an issue when it is not, false when
     * storage could not be read.
     */
    private function objectIssue(MediaDerivativeKind $kind, string $key): MediaDerivativeIssue|false|null
    {
        $metadata = $this->storage->objectMetadata($kind->disk(), $key);
        if ($metadata === null) {
            try {
                // objectMetadata() also answers null on a storage error.
                return $this->storage->fileExists($kind->disk(), $key) ? false : MediaDerivativeIssue::ObjectMissing;
            } catch (\Throwable) {
                return false;
            }
        }
        $limit = $kind->maxBytes();

        return match (true) {
            $metadata['size'] < 1 => MediaDerivativeIssue::Empty,
            $limit > 0 && $metadata['size'] > $limit => MediaDerivativeIssue::Oversized,
            default => null,
        };
    }
}
