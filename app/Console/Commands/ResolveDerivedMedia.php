<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\HlsService;
use App\Services\Media\PdqImageService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reads back what the out-of-band workers derived from finished uploads: each
 * photo's PDQ hash (image-hashing worker) and each video's content id and
 * perceptual matches (transcoder). Resolving them is what raises the
 * near-duplicate flags, and otherwise only happens when someone plays a video
 * or an admin opens the moderation list, so an item nobody looked at was
 * never compared. It is also the only place a video's perceptual matches are
 * read, so page builds (the admin review queue included) never wait on an
 * extra storage call per row. Rejected items are skipped.
 *
 * A bounded batch per run, least recently attempted first
 * (`derived_lookup_attempted_at`, stamped for every row a run picks up,
 * whatever the outcome), so neither a row whose worker output is not there
 * yet nor one whose lookup keeps failing can starve the rest; a failed row
 * stays eligible and comes round again. The services themselves rate-limit
 * rechecks of the same row.
 */
class ResolveDerivedMedia extends Command
{
    protected $signature = 'media:resolve-derived {--limit= : Rows of each kind to check this run (default: media.resolve_batch_size)}';

    protected $description = 'Resolve pending PDQ hashes and HLS content ids for finished uploads, raising their near-duplicate flags.';

    public function handle(PdqImageService $pdq, HlsService $hls): int
    {
        $limit = max(1, (int) ($this->option('limit') ?? config('media.resolve_batch_size', 200)));

        $photos = $this->resolve(
            Media::query()->where('type', MediaType::Photo->value)->whereNull('pdq_hash'),
            'pdq_checked_at', $limit, fn (Media $photo): bool => $pdq->ensureResolved($photo),
        );

        // Without an HLS bucket there are no mappings or metadata to read.
        $hlsDisk = (string) config('media.hls_disk', 'hls');
        $hlsConfigured = (string) config("filesystems.disks.{$hlsDisk}.bucket", '') !== '';

        $videos = ! $hlsConfigured ? [0, 0] : $this->resolve(
            Media::query()->where('type', MediaType::Video->value)->whereNull('hls_content_id'),
            'hls_checked_at', $limit, fn (Media $video): bool => $hls->ensureResolved($video),
        );

        // Resolved videos whose perceptual matches have not been read (or whose
        // read found no record, retried daily) get them now, so their
        // similar-video flags appear. Never-read rows first.
        $similar = ! $hlsConfigured ? [0, 0] : $this->resolve(
            Media::query()->where('type', MediaType::Video->value)->whereNotNull('hls_content_id')
                ->where(fn (Builder $due) => $due->whereNull('hls_similarity_checked_at')->orWhere(
                    fn (Builder $unknown) => $unknown->whereNull('hls_similar_content_ids')
                        ->where('hls_similarity_checked_at', '<', now()->subHours(HlsService::UNKNOWN_SIMILARITY_RECHECK_HOURS)),
                )),
            'hls_similarity_checked_at', $limit, fn (Media $video): bool => $hls->backfillPerceptualMatches($video),
        );

        $this->info("photos: {$photos[0]} hashed of {$photos[1]} checked; videos: {$videos[0]} resolved of {$videos[1]} checked; similar-video matches: {$similar[0]} read of {$similar[1]} checked");

        return self::SUCCESS;
    }

    /**
     * @param  Builder<Media>  $query
     * @param  callable(Media): bool  $resolve
     * @return array{0: int, 1: int}
     */
    private function resolve(Builder $query, string $checkedColumn, int $limit, callable $resolve): array
    {
        $rows = $query->where('upload_status', 'ready')
            // A rejected item's processing references were removed on
            // rejection; reading the worker output back would restore them.
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            // Never-attempted rows first (NULL sorts first ascending on SQLite
            // and MariaDB), then the least recently attempted, so failures
            // rotate out of the next batch; then never-checked first.
            ->orderBy('derived_lookup_attempted_at')
            ->orderBy($checkedColumn)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($rows->isNotEmpty()) {
            // Stamped before the lookups, so a run that dies midway still
            // rotates the rows it picked up. Only this column changes.
            Media::withTrashed()->whereKey($rows->modelKeys())->toBase()->update(['derived_lookup_attempted_at' => now()]);
        }

        $resolved = 0;
        foreach ($rows as $media) {
            try {
                $resolved += $resolve($media) ? 1 : 0;
            } catch (\Throwable $e) {
                // One unreadable object must not stop the rest of the batch.
                report($e);
                $this->warn("media #{$media->id}: {$e->getMessage()}");
            }
        }

        return [$resolved, $rows->count()];
    }
}
