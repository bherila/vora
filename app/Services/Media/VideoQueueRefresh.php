<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Models\Media;

/**
 * Reads the video workers' output for Media processing off the request path:
 * after the response of a page poll, and from the schedule.
 */
class VideoQueueRefresh
{
    /** Videos whose finished stream is looked for in one refresh. */
    private const MAX_LOOKUPS = 20;

    private const LOOKUP_SECONDS = 10;

    public function __construct(
        private readonly VideoQueue $queue,
        private readonly VideoWorkerRecords $records,
        private readonly HlsService $hls,
    ) {}

    /**
     * Refresh once the response is sent, for one request each
     * VideoWorkerRecords::FRESH_SECONDS however many pages are open.
     */
    public function afterResponse(): void
    {
        if ($this->records->claimRefresh()) {
            defer(function (): void {
                $this->findFinished();
                $this->readRecords();
            }, 'media.video-queue-refresh');
        }
    }

    public function readRecords(): void
    {
        $this->records->refresh($this->queue->unfinishedSourceKeys());
    }

    /**
     * Notice a finished video sooner than the scheduled media:resolve-derived
     * does. HlsService limits how often each one is looked up.
     */
    private function findFinished(): void
    {
        $deadline = microtime(true) + self::LOOKUP_SECONDS;
        $due = now()->subMinutes(HlsService::RECHECK_AFTER_MINUTES);
        $rows = $this->queue->unfinished()
            ->where(fn ($rows) => $rows
                ->where(fn ($video) => $video->where('type', MediaType::Video->value)->where(fn ($at) => $at->whereNull('hls_checked_at')->orWhere('hls_checked_at', '<=', $due)))
                ->orWhere(fn ($clip) => $clip->where('type', MediaType::Photo->value)->where(fn ($at) => $at->whereNull('live_hls_checked_at')->orWhere('live_hls_checked_at', '<=', $due))))
            ->reorder('updated_at')->orderBy('id')->limit(self::MAX_LOOKUPS)->get();
        foreach ($rows as $media) {
            if (microtime(true) >= $deadline) {
                return;
            }
            try {
                /** @var Media $media */
                $media->type->isVideo() ? $this->hls->ensureResolved($media) : $this->hls->ensureLiveResolved($media);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
