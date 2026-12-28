<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Wakes the video workers (s3-hls-transcoder's cmd/transcoder and
 * cmd/framegrabber) over their POST /wake endpoint. A wake carries no data and
 * is only a hint: each worker also scans on its own schedule, so an unset URL
 * or a failed call delays the work and never loses it.
 */
class VideoWorkerWaker
{
    public function frameWorker(): void
    {
        $this->wake('frame worker', config('media.moments.framegrabber_wake_url'), config('media.moments.framegrabber_wake_token'));
    }

    /**
     * Wake the transcoder once the current request, job or command is over, so
     * a slow or unreachable worker never holds up an upload or an approval, and
     * a command that copies many videos wakes it once.
     */
    public function transcoderWhenDone(): void
    {
        if (! filled(config('media.transcoder_wake_url'))) {
            return;
        }
        // After a rollback the copy is discarded, so there is nothing to encode.
        DB::afterCommit(fn () => defer(
            fn () => $this->wake('transcoder', config('media.transcoder_wake_url'), config('media.transcoder_wake_token')),
            'media.wake-transcoder',
            // The copy is stored even when the rest of the request fails.
            always: true,
        ));
    }

    private function wake(string $worker, mixed $url, mixed $token): void
    {
        if (! is_string($url) || $url === '') {
            return;
        }
        try {
            $request = Http::timeout(2)->connectTimeout(2);
            if (is_string($token) && $token !== '') {
                $request = $request->withToken($token);
            }
            $request->post($url)->throw();
        } catch (\Throwable $e) {
            Log::warning('Video worker wake failed.', ['worker' => $worker, 'error' => $e->getMessage()]);
        }
    }
}
