<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventMediaQueries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * One review decision, taken against the locked row and the version the
 * reviewer saw. Administrators decide on any media. An Event's host decides
 * only on uploads waiting in their own Event, and only for that Event:
 *
 * - A host's rejection covers that one upload. An administrator's also takes
 *   down every other upload of the same verified original.
 * - A host cannot approve a file an administrator has rejected.
 */
final class MediaReview
{
    public function __construct(
        private readonly MediaModerationService $moderation,
        private readonly EventMediaQueries $queue,
    ) {}

    /**
     * @param  array<string, mixed>  $input  validated: action, notes, review_version and the pending_event_* flags
     * @return JsonResponse|Media|array{changed: Media} a refusal, the row as decided, or the row as it is now when it changed
     */
    public function decide(User $actor, Media $media, array $input, bool $asHost = false): JsonResponse|Media|array
    {
        $action = (string) $input['action'];
        $batch = filter_var($input['pending_event_photo'] ?? false, FILTER_VALIDATE_BOOL);
        $grid = $asHost || filter_var($input['pending_event_review'] ?? false, FILTER_VALIDATE_BOOL);

        // Moderate a fresh, locked row: the scheduled pre-review preparation
        // copies objects under the same lock, and a route-bound model loaded
        // before it finished would miss (and so never delete) those copies.
        return DB::transaction(function () use ($actor, $media, $input, $action, $batch, $grid, $asHost): JsonResponse|Media|array {
            // Owner before media, the order uploads lock in: approving can
            // group the item into its owner's feed update, which locks the
            // owner, and a finishing upload holds the owner first.
            if ($media->user_id !== null) {
                User::withTrashed()->whereKey($media->user_id)->lockForUpdate()->first();
            }
            $media = Media::withTrashed()->whereKey($media->id)->lockForUpdate()->first();
            if (! $media instanceof Media) {
                abort(404);
            }

            // Guard the same bypass as the listing: never let a not-yet-uploaded
            // row be approved/rejected.
            if (! $media->isReady()) {
                return response()->json([
                    'success' => false,
                    'message' => __('This upload has not completed yet and cannot be reviewed.'),
                ], 422);
            }

            // The batch reviews stills from the Event queue. A byte version alone
            // cannot tell us another moderator rejected an unchanged original.
            if ($batch && ! $media->canBatchApproveEventPhoto()) {
                return response()->json([
                    'success' => false,
                    'message' => __('This photo is no longer eligible for bulk approval.'),
                ], 409);
            }

            if ($grid && ! $media->isPendingEventUpload()) {
                return response()->json([
                    'success' => false,
                    'message' => __('This upload is no longer awaiting Event review.'),
                ], 409);
            }

            // Read again under the lock: the upload may have moved to another
            // Event, or this person may no longer host it.
            abort_if($asHost && ! $this->queue->canReview($actor, $media), 404, __('Not found.'));
            if ($asHost && $action === 'approve' && $this->administratorRejected($media)) {
                return response()->json([
                    'success' => false,
                    'message' => __('A site administrator needs to review this upload.'),
                ], 409);
            }

            $notes = $input['notes'] ?? null;
            if (in_array($action, ['hide', 'restore', 'keep_hidden'], true)) {
                abort_unless(in_array($media->purpose, [MediaPurpose::Gallery, MediaPurpose::Event], true) && ! $media->trashed() && ! $media->isRejected(), 422);
                abort_unless($media->isGalleryHidden() === ($action !== 'hide'), 409);
                abort_if($action === 'keep_hidden' && $media->moderation_status !== ModerationStatus::Requested, 409);
            }
            abort_if($action === 'approve' && $media->isGalleryHidden(), 409, __('Use Restore to clear this restriction.'));
            if ($action !== 'reject') {
                // Never publish bytes the reviewer could not have seen: a video,
                // and a Live Photo's clip, are approved only from a review copy.
                $videoPending = $media->type->isVideo() && $media->reviewed_object_key === null;
                $clipPending = $media->hasLiveClip() && $media->live_reviewed_object_key === null;
                if ($media->isPendingReview() && ($videoPending || $clipPending)) {
                    return response()->json([
                        'success' => false,
                        'code' => 'review_copy_pending',
                        'message' => $clipPending
                            ? __('This Live Photo’s motion is still being prepared for review. Try again in a minute.')
                            : __('This video is still being prepared for review. Try again in a minute.'),
                    ], 409);
                }
            }
            $reviewed = $input['review_version'] ?? null;
            if (($grid || $action !== 'reject') && $reviewed !== null && ! hash_equals($media->reviewVersion(), $reviewed)) {
                // Grid rejections must also match the reviewer's selection.
                return ['changed' => $media];
            }
            if ($action !== 'reject') {
                $ok = in_array($action, ['hide', 'keep_hidden'], true)
                    ? $this->moderation->hide($media, $actor, $notes)
                    : $this->moderation->approve($media, $actor, $notes, $action === 'restore');
                if (! $ok) {
                    return response()->json([
                        'success' => false,
                        'message' => __('Media could not be copied into reviewed storage.'),
                    ], 422);
                }
            } else {
                $asHost ? $this->moderation->rejectUpload($media, $actor, $notes)
                    : $this->moderation->reject($media, $actor, $notes);
            }

            return $media;
        }, $action === 'reject' ? 3 : 1);
    }

    /** @return array{success: false, code: string, message: string} */
    public static function changedMessage(): array
    {
        return [
            'success' => false,
            'code' => 'review_version_changed',
            'message' => __('This media changed after you opened it. Review it again before deciding.'),
        ];
    }

    /**
     * Whether a site administrator rejected this file anywhere, whoever sent
     * it. The uploader's browser reports the hash, so this catches the same
     * file sent again, not someone set on altering it.
     */
    private function administratorRejected(Media $media): bool
    {
        return $media->file_hash !== null && Media::withTrashed()
            ->where('moderation_status', ModerationStatus::Rejected->value)
            ->where('file_hash', $media->file_hash)->whereKeyNot($media->id)
            ->whereDoesntHave('moderator', fn (Builder $moderator) => $moderator->where('is_admin', false)->where('id', '!=', 1))
            ->exists();
    }
}
