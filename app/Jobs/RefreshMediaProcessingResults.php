<?php

namespace App\Jobs;

use App\Enums\MediaType;
use App\Models\Media;
use App\Services\Media\HlsService;
use App\Services\Media\PdqImageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Reads back worker results (a video's stream mapping, a photo's PDQ hash) for
 * rows a page showed as unresolved, off the request path. Queued by
 * MediaProcessingRefresh, which coalesces repeats and bounds the batch; this
 * job bounds its own running time. Anything left over, or failed, is picked up
 * by the next refresh or the scheduled media:resolve-derived run, so a missed
 * refresh only delays a result and never hides it.
 */
class RefreshMediaProcessingResults implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** One attempt: the schedule is the retry. */
    public int $tries = 1;

    public int $timeout = 60;

    /** Stop starting new lookups after this long. */
    public const BUDGET_SECONDS = 20;

    /**
     * @param  list<int>  $mediaIds
     */
    public function __construct(public readonly array $mediaIds) {}

    public function handle(HlsService $hls, PdqImageService $pdq): void
    {
        $deadline = microtime(true) + self::BUDGET_SECONDS;

        // Fresh rows: a refresh queued before a moderation action must see the
        // row as it is now (ensureResolved also refuses rejected rows and
        // applies its result only if the row is unchanged).
        $rows = Media::query()->whereKey($this->mediaIds)->orderBy('id')->get();
        foreach ($rows as $media) {
            if (microtime(true) >= $deadline) {
                break;
            }
            try {
                match ($media->type) {
                    MediaType::Video => $hls->ensureResolved($media),
                    MediaType::Photo => $pdq->ensureResolved($media),
                    default => null,
                };
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
