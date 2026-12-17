<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Models\MediaObject;
use App\Services\Media\MediaObjectService;
use App\Services\Media\PdqImageService;
use App\Services\Media\VerifiedOriginals;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ConsolidateApproved extends Command
{
    protected $signature = 'media:consolidate-approved {--dry-run} {--apply} {--limit=30} {--after-id=0}';

    protected $description = 'Verify duplicate approved stills and optionally release their original upload';

    public function handle(VerifiedOriginals $verifier, MediaObjectService $objects, PdqImageService $pdq): int
    {
        $apply = (bool) $this->option('apply');
        if (($apply && $this->option('dry-run')) || config('media.deduplicate_originals')) {
            $this->error('Choose one mode and disable cross-account deduplication first.');

            return self::FAILURE;
        }

        $batch = $this->candidates()->where('media.id', '>', max(0, (int) $this->option('after-id')))
            ->orderBy('media.id')->limit(max(1, min(100, (int) $this->option('limit'))))->get();
        $eligible = $bytes = $failed = 0;
        foreach ($batch as $photo) {
            try {
                // No database lock during remote reads. Never trust client hashes.
                if ($verifier->digest($photo, $photo->object_key) !== $verifier->digest($photo, $photo->reviewed_object_key)) {
                    throw new \RuntimeException('Original differs from review.');
                }
                $ready = DB::transaction(function () use ($photo, $apply, $objects, $pdq): bool {
                    $current = $this->candidates()->whereKey($photo->id)->lockForUpdate()->first();
                    if (! $current || $current->original_object_id !== $photo->original_object_id
                        || $current->reviewed_object_id !== $photo->reviewed_object_id
                        || $current->object_key !== $photo->object_key || $current->reviewed_object_key !== $photo->reviewed_object_key
                        || $current->disk !== $photo->disk || $current->size_bytes !== $photo->size_bytes) {
                        return false;
                    }
                    $source = MediaObject::lockForUpdate()->findOrFail($current->original_object_id);
                    $target = MediaObject::lockForUpdate()->findOrFail($current->reviewed_object_id);
                    if ($source->disk !== $current->disk || $target->disk !== $current->disk
                        || $source->key !== $current->object_key || $target->key !== $current->reviewed_object_key
                        || ! $objects->canRelease($source, $current)) {
                        return false;
                    }
                    if ($apply) {
                        $pdq->deleteMapping($current);
                        $current->object_key = $current->reviewed_object_key;
                        if (! Media::withoutTimestamps(fn () => $current->saveQuietly())) {
                            throw new \RuntimeException('Could not attach reviewed copy.');
                        }
                    }

                    return true;
                }, 3);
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

    /** @return Builder<Media> */
    private function candidates(): Builder
    {
        return Media::query()->select('media.*')
            ->join('media_objects as src', 'media.original_object_id', '=', 'src.id')
            ->join('media_objects as dest', 'media.reviewed_object_id', '=', 'dest.id')
            ->whereColumn('src.id', '!=', 'dest.id')
            ->where('media.type', MediaType::Photo->value)->whereNull('media.live_object_key')
            ->where('media.moderation_status', ModerationStatus::Approved->value)
            ->where('media.upload_status', 'ready')->whereNull('media.multipart_upload_id')
            ->whereBetween('media.size_bytes', [1, MediaType::Photo->maxBytes()])
            ->whereIn('src.kind', ['original', 'reviewed'])->where('dest.kind', 'reviewed')
            ->whereNull('src.sha256')->whereNull('dest.sha256')
            ->whereNull('src.retired_at')->whereNull('dest.retired_at')
            ->whereNull('src.delete_after')->whereNull('dest.delete_after')->whereNull('dest.put_until')
            ->where(fn ($q) => $q->whereNull('src.put_until')->orWhere('src.put_until', '<', now()))
            ->where(fn ($q) => $q->whereNull('src.verification_attempted_at')->orWhere('src.verification_attempted_at', '<', now()->subHours(24)));
    }
}
