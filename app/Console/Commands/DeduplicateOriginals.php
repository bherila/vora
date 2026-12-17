<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\VerifiedOriginals;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class DeduplicateOriginals extends Command
{
    protected $signature = 'media:deduplicate-originals {--enable : Require clean reconciliation and unlock the scheduled sweep} {--limit=20}';

    protected $description = 'Verify and share exact original bytes without changing uploader records or reviewed copies.';

    public function handle(VerifiedOriginals $worker): int
    {
        if (! config('media.deduplicate_originals')) {
            $this->info('Original deduplication is disabled.');

            return self::SUCCESS;
        }

        $videos = config('media.deduplicate_videos');
        if ($videos && (empty(config('media.hls_keks')) || ! trim((string) config('media.reviewed_key_prefix'), '/'))) {
            $this->error('Video deduplication requires HLS key support and a reviewed source prefix.');

            return self::FAILURE;
        }

        // Disk aliases can stay the same while an instance changes buckets.
        $stores = [];
        foreach ([...config('media.disks'), config('media.thumbnail_disk')] as $disk) {
            $stores[$disk] = Arr::only(config("filesystems.disks.{$disk}", []), ['driver', 'root', 'bucket', 'endpoint']);
        }
        $gate = 'verified-originals:'.hash('sha256', json_encode([
            $stores, config('media.key_prefix'), config('media.reviewed_key_prefix'), $videos,
        ], JSON_THROW_ON_ERROR));
        if ($this->option('enable')) {
            Cache::forget($gate);
            if ($this->call('media:reconcile-objects') !== self::SUCCESS) {
                $this->error('Resolve media object drift before enabling sharing.');

                return self::FAILURE;
            }
            Cache::forever($gate, true);
            $this->info('Reconciliation passed. Scheduled deduplication enabled.');

            return self::SUCCESS;
        }
        if (Cache::get($gate) !== true) {
            $this->error('Run media:deduplicate-originals --enable to check storage first.');

            return self::FAILURE;
        }

        $limit = max(1, min(100, (int) $this->option('limit')));
        $batch = Media::query()->select('media.*')
            ->join('media_objects as source', 'media.original_object_id', '=', 'source.id')
            ->where('media.upload_status', 'ready')
            ->where('media.moderation_status', '!=', ModerationStatus::Rejected->value)
            ->whereNotNull('media.reviewed_object_id')->whereNull('media.multipart_upload_id')
            ->where(function ($query) use ($videos): void {
                foreach ($videos ? [MediaType::Photo, MediaType::Video] : [MediaType::Photo] as $type) {
                    $query->orWhere(fn ($q) => $q->where('media.type', $type->value)
                        ->whereBetween('media.size_bytes', [1, $type->maxBytes()]));
                }
            })
            ->where('source.kind', 'original')->whereNull('source.sha256')
            ->whereNull('source.retired_at')->whereNull('source.delete_after')
            ->where(fn ($q) => $q->whereNull('source.put_until')->orWhere('source.put_until', '<', now()))
            ->where(fn ($q) => $q->whereNull('source.verification_attempted_at')->orWhere('source.verification_attempted_at', '<', now()->subHour()))
            ->orderBy('source.verification_attempted_at')->orderBy('media.id')->limit($limit)->get();
        $verified = $failed = 0;
        foreach ($batch as $item) {
            try {
                $verified += (int) $worker->verify($item);
            } catch (\Throwable $error) {
                Log::warning('Original verification failed.', ['media_id' => $item->id, 'error' => $error::class]);
                $failed++;
            }
        }

        $this->info("Verified {$verified} original(s), {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
