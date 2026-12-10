<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\PdqImageService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where the solid photo borders stand (MEDIA_PHOTO_BORDERS), for deciding
 * when to move from "detect" to "on": how many photos the image worker has
 * measured, how many have a border, how many it could not measure, how many an
 * admin chose to show whole, and the photos it would crop the most (the
 * likeliest to be wrong), to look at first.
 *
 * Read-only. Rejected photos are left out: borders are never read for them.
 */
class PhotoBorderReport extends Command
{
    protected $signature = 'media:border-report
        {--samples=10 : Most-cropped photos to list}
        {--json : Emit machine-readable JSON}';

    protected $description = 'Report how many photos have a solid border measured, found, failed or overruled';

    public function handle(): int
    {
        $samples = max(0, (int) $this->option('samples'));
        $photos = fn (): Builder => Media::query()
            ->where('type', MediaType::Photo->value)
            ->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value);

        $counts = [
            'photos' => $photos()->count(),
            'hashed' => $photos()->whereNotNull('pdq_hash')->count(),
            'measured' => 0,
            'not_measured' => $photos()->whereNotNull('pdq_hash')->whereNull('photo_border')->count(),
            'with_border' => 0,
            'without_border' => 0,
            'failed' => 0,
            'shown_whole' => 0,
            // Bordered photos whose inner picture the worker has hashed (for
            // duplicate checks), and those still waiting for it.
            'picture_hashed' => $photos()->whereNotNull('border_pdq_hash')->count(),
            'picture_hash_pending' => $photos()->where('border_pdq_pending', true)->count(),
        ];

        /** @var list<array{ulid: string, kept: float, shown_whole: bool}> $cropped */
        $cropped = [];
        $photos()->whereNotNull('photo_border')
            ->select(['id', 'ulid', 'photo_border', 'photo_border_ignored_at'])
            ->lazyById(500)
            ->each(function (Media $photo) use (&$counts, &$cropped): void {
                $counts['measured']++;
                $border = is_array($photo->photo_border) ? $photo->photo_border : [];
                $crop = $border['crop'] ?? null;
                if (! is_array($crop)) {
                    $counts[($border['failed'] ?? false) === true ? 'failed' : 'without_border']++;

                    return;
                }
                $counts['with_border']++;
                $shownWhole = $photo->photo_border_ignored_at !== null;
                if ($shownWhole) {
                    $counts['shown_whole']++;
                }
                $cropped[] = [
                    'ulid' => $photo->ulid,
                    'kept' => (float) ($crop['width'] ?? 1) * (float) ($crop['height'] ?? 1),
                    'shown_whole' => $shownWhole,
                ];
            });

        // Least kept first: the boldest crops are the ones to check.
        usort($cropped, fn (array $a, array $b): int => $a['kept'] <=> $b['kept']);
        $most = array_map(fn (array $photo): array => [
            'ulid' => $photo['ulid'],
            'kept_percent' => round($photo['kept'] * 100, 1),
            'shown_whole' => $photo['shown_whole'],
            'url' => url('/m/'.$photo['ulid']),
        ], array_slice($cropped, 0, $samples));

        $report = ['mode' => PdqImageService::photoBorderMode(), 'counts' => $counts, 'most_cropped' => $most];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line("MEDIA_PHOTO_BORDERS: {$report['mode']}");
        if ($report['mode'] === 'off') {
            $this->warn('Borders are not read while off: set MEDIA_PHOTO_BORDERS=detect to collect them.');
        }
        $this->table(['', 'Photos'], [
            ['Photos (not rejected)', $counts['photos']],
            ['Hashed by the image worker', $counts['hashed']],
            ['Border measured', $counts['measured']],
            ['Hashed, border not measured yet', $counts['not_measured']],
            ['With a border', $counts['with_border']],
            ['  of which shown whole by an admin', $counts['shown_whole']],
            ['  picture inside hashed (duplicate checks)', $counts['picture_hashed']],
            ['  picture inside not hashed yet', $counts['picture_hash_pending']],
            ['Without a border', $counts['without_border']],
            ['Could not be measured', $counts['failed']],
        ]);

        if ($most !== []) {
            $this->line('Most cropped (check these first):');
            $this->table(['Kept', 'Shown whole', 'Photo'], array_map(
                fn (array $photo): array => [$photo['kept_percent'].'%', $photo['shown_whole'] ? 'yes' : '', $photo['url']],
                $most,
            ));
        }

        return self::SUCCESS;
    }
}
