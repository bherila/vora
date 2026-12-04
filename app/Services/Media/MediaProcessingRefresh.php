<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Jobs\RefreshMediaProcessingResults;
use App\Models\Media;
use Illuminate\Support\Facades\Cache;

/**
 * Queues a background read of worker results for rows a page is about to show
 * as unresolved, so building the page never waits on object storage. Bounded:
 * at most MAX_PER_REFRESH rows per call, each row at most once per
 * COALESCE_SECONDS however many pages ask (the services rate-limit their own
 * rechecks on top), and one queued job per call.
 */
class MediaProcessingRefresh
{
    public const MAX_PER_REFRESH = 50;

    public const COALESCE_SECONDS = 60;

    /**
     * Returns every row still waiting on a worker result, including rows a
     * refresh queued by an earlier page is already reading: a client polls all
     * of them, while a job is dispatched only for rows not already queued.
     *
     * @param  iterable<Media>  $media
     * @return list<int> ids a client should poll
     */
    public function queue(iterable $media): array
    {
        $watch = [];
        $ids = [];
        foreach ($media as $item) {
            if (count($watch) >= self::MAX_PER_REFRESH) {
                break;
            }
            if (! $this->needsRefresh($item)) {
                continue;
            }
            $watch[] = $item->id;
            if (Cache::add('media:processing-refresh:'.$item->id, true, self::COALESCE_SECONDS)) {
                $ids[] = $item->id;
            }
        }

        if ($ids !== []) {
            try {
                // With the sync driver a plain dispatch would run inside the
                // request; run it after the response is sent instead.
                config('queue.default') === 'sync'
                    ? RefreshMediaProcessingResults::dispatchAfterResponse($ids)
                    : RefreshMediaProcessingResults::dispatch($ids);
            } catch (\Throwable $e) {
                // The queue being unavailable must not fail the page; the
                // scheduled media:resolve-derived run still resolves these rows.
                report($e);
                foreach ($ids as $id) {
                    Cache::forget('media:processing-refresh:'.$id);
                }

                return array_values(array_diff($watch, $ids));
            }
        }

        return $watch;
    }

    public function needsRefresh(Media $media): bool
    {
        if (! $media->isReady() || $media->isRejected()) {
            return false;
        }

        return match ($media->type) {
            MediaType::Video => ! $media->isHlsReady(),
            MediaType::Photo => $media->pdq_hash === null,
            default => false,
        };
    }
}
