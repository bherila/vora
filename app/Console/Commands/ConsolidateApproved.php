<?php

namespace App\Console\Commands;

use App\Models\MediaObject;
use App\Services\Media\PhotoConsolidation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class ConsolidateApproved extends Command
{
    protected $signature = 'media:consolidate-approved {--dry-run} {--apply} {--limit=30} {--after-id=0}';

    protected $description = 'Verify duplicate approved stills and optionally release their original upload';

    public function handle(PhotoConsolidation $service): int
    {
        $apply = (bool) $this->option('apply');
        if (($apply && $this->option('dry-run')) || config('media.deduplicate_originals')) {
            $this->error('Choose one mode and disable cross-account deduplication first.');

            return self::FAILURE;
        }

        $batch = $service->candidates()->where('media.id', '>', max(0, (int) $this->option('after-id')))
            ->orderBy('media.id')->limit(max(1, min(100, (int) $this->option('limit'))))->get();
        $eligible = $bytes = $failed = 0;
        foreach ($batch as $photo) {
            try {
                $ready = $service->check($photo, $apply);
                if ($ready) {
                    $eligible++;
                    $bytes += $photo->size_bytes;
                }
            } catch (\Throwable $error) {
                $failed++;
                if ($apply) {
                    Log::warning('Photo consolidation failed.', ['media_id' => $photo->id, 'error' => $error::class]);
                }
            }
            if ($apply) {
                // Rotate inaccessible or pinned files behind fresh work.
                MediaObject::whereKey($photo->original_object_id)->whereNull('retired_at')
                    ->update(['verification_attempted_at' => now()]);
            }
        }
        $last = $batch->last()?->id ?? 0;
        $this->info(($apply ? 'apply' : 'dry-run')." scanned={$batch->count()} eligible={$eligible} bytes={$bytes} failed={$failed} last_id={$last}");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
