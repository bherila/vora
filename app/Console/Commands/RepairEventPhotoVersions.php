<?php

namespace App\Console\Commands;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Event;
use App\Models\Media;
use App\Services\Events\EventPhotoEdits;
use App\Services\Events\EventPhotoVersions;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class RepairEventPhotoVersions extends Command
{
    protected $signature = 'events:repair-photo-versions {event : Event ULID} {--owner= : Uploader ID}
        {--version-suffix= : Pair a suffixed edit with its exact unsuffixed original, e.g. copy}
        {--apply : Write the reported changes. The default is a dry run}';

    protected $description = 'Measure thumbnail colour and optionally repair named pairs in one Event for one uploader.';

    public function handle(EventPhotoVersions $versions, EventPhotoEdits $edits): int
    {
        $owner = filter_var($this->option('owner'), FILTER_VALIDATE_INT);
        $event = Event::query()->where('ulid', $this->argument('event'))->first();
        $suffix = (string) $this->option('version-suffix');
        if (! $event || ! $owner || $owner < 1 || mb_strlen($suffix) > 64) {
            $this->error('Supply an Event ULID, a positive --owner ID and an optional suffix of at most 64 characters.');

            return self::INVALID;
        }
        $query = Media::query()->where('event_id', $event->id)->where('user_id', $owner)
            ->where('purpose', MediaPurpose::Event)->where('type', MediaType::Photo)
            ->where('upload_status', 'ready')->where('moderation_status', ModerationStatus::Approved)
            ->orderBy('id')->limit(10001);
        $photos = (clone $query)->get();
        if ($photos->isEmpty() || $photos->count() > 10000) {
            $this->error('Expected between 1 and 10,000 ready, approved photos in this scope.');

            return self::FAILURE;
        }
        $photos = $photos->filter(fn (Media $photo) => EventPhotoVersions::supportsMime($photo->mime_type));
        $files = $photos->groupBy('original_filename');
        $pairs = $scores = [];
        $matched = $skipped = $missing = 0;
        foreach ($photos as $photo) {
            if ($photo->photo_colour_score === null) {
                $score = $versions->inspect($photo, compare: false)['score'];
                if ($score === null) {
                    $missing++;
                } else {
                    $scores[$score][] = $photo->id;
                }
            }
            $name = (string) $photo->original_filename;
            $original = EventPhotoVersions::originalName($name, $suffix);
            if ($original === null) {
                continue;
            }
            $candidates = $files->get($original);
            if ($candidates?->count() !== 1 || $files->get($name)->count() !== 1
                || EventPhotoVersions::originalName($original, $suffix) !== null
                || $files->has(pathinfo($name, PATHINFO_FILENAME).$suffix.'.'.pathinfo($name, PATHINFO_EXTENSION))) {
                $this->warn("Skipped missing or ambiguous match for {$photo->ulid}.");
                $skipped++;

                continue;
            }
            $root = $candidates->first();
            if ($root->curated_group_ulid || $photo->curated_group_ulid) {
                if ($root->curated_group_ulid === $photo->curated_group_ulid && $root->version_cover) {
                    $matched++;
                } else {
                    $this->warn("Kept an existing manual choice for {$photo->ulid}.");
                    $skipped++;
                }

                continue;
            }
            $pairs[$root->id] = $photo->id;
            $this->line("Pair {$root->ulid} (cover) with {$photo->ulid}");
        }

        $apply = $this->option('apply');
        $this->info(sprintf('%s: %d pairs to group, %d already grouped, %d skipped, %d scores to record, %d unavailable thumbnails.',
            $apply ? 'Plan' : 'Dry run', count($pairs), $matched, $skipped, array_sum(array_map('count', $scores)), $missing));
        if ($apply && ($scores || $pairs)) {
            // No thumbnail I/O inside the transaction. Detect additions, changed names,
            // intervening manual edits and moves before writing even the first pair.
            DB::transaction(function () use ($query, $event, $photos, $scores, $pairs, $edits): void {
                Event::query()->lockForUpdate()->findOrFail($event->id);
                $locked = (clone $query)->lockForUpdate()->get()->filter(fn (Media $photo) => EventPhotoVersions::supportsMime($photo->mime_type));
                if ($this->snapshot($photos) !== $this->snapshot($locked)) {
                    throw new \RuntimeException('Photos changed while measuring. Run the audit again.');
                }
                foreach ($scores as $score => $ids) {
                    Media::query()->whereIntegerInRaw('id', $ids)->update(['photo_colour_score' => $score]);
                }
                foreach ($pairs as $root => $copy) {
                    $edits->group([$root, $copy], $root);
                }
            });
            $this->info('Applied.');
        }

        return $skipped ? self::FAILURE : self::SUCCESS;
    }

    /** @param Collection<int,Media> $photos */
    private function snapshot(Collection $photos): string
    {
        $hash = hash_init('sha256');
        foreach ($photos as $photo) {
            hash_update($hash, serialize($photo->getAttributes()));
        }

        return hash_final($hash);
    }
}
