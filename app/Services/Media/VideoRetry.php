<?php

namespace App\Services\Media;

use App\Jobs\PrepareVideoForReview;
use App\Models\Media;
use App\Models\User;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\Support\ClientIp;
use Illuminate\Http\Request;

/**
 * "Try again" on Media processing: forget why a video failed, look for its
 * result again, and wake the transcoder. Repeating it does no harm: at worst a
 * broken file fails as often as it did before.
 */
class VideoRetry
{
    public function __construct(
        private readonly VideoQueue $queue,
        private readonly VideoWorkerRecords $records,
        private readonly VideoWorkerWaker $waker,
    ) {}

    public function retry(Request $request, User $admin, Media $media): void
    {
        $video = $media->type->isVideo();
        $copied = ($video ? $media->reviewed_object_key : $media->live_reviewed_object_key) !== null || ! $media->isPendingReview();
        // Before the row: if storage refuses, the video stays listed as it is.
        $this->records->forgetFailure($this->queue->sourceKey($media));
        // Only columns about looking for the result, so not updated_at.
        Media::query()->whereKey($media->id)->toBase()->update($video
            ? ['derived_lookup_attempts' => 0, 'derived_lookup_alerted_at' => null, 'hls_checked_at' => null]
            : ['live_hls_checked_at' => null]);

        AuthAuditLog::query()->create([
            'user_id' => $admin->id,
            'acting_user_id' => $admin->id,
            'email' => $admin->email,
            'event' => 'media_transcode_retried',
            'auth_method' => 'admin',
            'succeeded' => true,
            'ip_address' => ClientIp::resolve($request),
            'user_agent' => $request->userAgent(),
            'metadata' => ['media_ulid' => $media->ulid, 'media_id' => $media->id, 'owner_user_id' => $media->user_id],
        ]);

        if ($copied) {
            $this->waker->transcoderWhenDone();
        } else {
            // It wakes the transcoder itself once the copy is made.
            config('queue.default') === 'sync'
                ? PrepareVideoForReview::dispatchAfterResponse($media->id)
                : PrepareVideoForReview::dispatch($media->id);
        }
    }
}
