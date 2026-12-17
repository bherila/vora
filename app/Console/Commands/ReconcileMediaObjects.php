<?php

namespace App\Console\Commands;

use App\Models\MediaObject;
use App\Services\Media\MediaObjectKeys;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Read-only. Report opaque identifiers, never legacy keys or signed URLs. */
final class ReconcileMediaObjects extends Command
{
    protected $signature = 'media:reconcile-objects';

    protected $description = 'Check media references, object rows and stored keys for drift without modifying them.';

    private int $issues = 0;

    public function handle(): int
    {
        $this->issues = 0;
        $disks = array_unique([...array_values(config('media.disks')), config('media.thumbnail_disk')]);

        DB::table('media')->chunkById(250, function ($rows): void {
            $ids = $rows->flatMap(fn ($row) => array_values(array_intersect_key((array) $row, array_flip(array_column(MediaObject::SLOTS, 0)))))->filter()->unique();
            $objects = MediaObject::whereKey($ids->all())->get()->keyBy('id');
            foreach ($rows as $row) {
                // Prune keeps an abandoned quota reservation until storage acknowledges deletion.
                if ($row->deleted_at && $row->upload_status === 'pending' && ! $row->original_object_id) {
                    continue;
                }
                $slots = MediaObject::slots($row);
                foreach (MediaObject::SLOTS as [$fk]) {
                    $object = $objects->get($row->$fk);
                    if (! isset($slots[$fk])) {
                        if ($row->$fk !== null) {
                            $this->drift('unexpected reference', $row->id, $fk);
                        }

                        continue;
                    }
                    [$disk, $key] = $slots[$fk];
                    if (! $object || $object->disk !== $disk || $object->key !== $key || $object->retired_at !== null) {
                        $this->drift('missing or mismatched object row', $row->id, $fk);
                    } elseif ($row->upload_status === 'ready' && ! Storage::disk($disk)->exists($key)) {
                        $this->drift('missing stored object', $object->id);
                    }
                }
            }
        });

        $captures = DB::table('video_moments')->whereNotNull('provisional_key')
            ->leftJoin('media_objects', 'media_objects.id', '=', 'provisional_object_id')
            ->select(['video_moments.id as moment_id', 'provisional_key', 'provisional_status', 'media_objects.key', 'media_objects.disk', 'retired_at']);
        foreach ($captures->lazyById(250, 'video_moments.id', 'moment_id') as $moment) {
            if ($moment->key !== $moment->provisional_key || $moment->disk !== config('media.thumbnail_disk') || $moment->retired_at !== null) {
                $this->drift('missing or mismatched capture', $moment->moment_id);
            } elseif ($moment->provisional_status === 'uploaded' && ! Storage::disk($moment->disk)->exists($moment->key)) {
                $this->drift('missing stored capture', $moment->moment_id);
            }
        }

        $unreferenced = MediaObject::whereNull('retired_at')->whereNull('delete_after')
            ->where(fn ($q) => $q->whereNull('put_until')->orWhere('put_until', '<=', now()))
            ->whereNotExists(fn ($q) => $q->from('video_moments')->whereColumn('provisional_object_id', 'media_objects.id'))
            ->whereNotExists(fn ($q) => $q->from('media_rebuild_objects')->whereColumn('object_id', 'media_objects.id'))
            ->whereNotExists(fn ($q) => $q->from('media_key_moves')->whereNull('old_deleted_at')
                ->whereColumn('media_key_moves.disk', 'media_objects.disk')->whereColumn('old_key', 'media_objects.key'));
        foreach (MediaObject::SLOTS as [$fk]) {
            $unreferenced->whereNotExists(fn ($q) => $q->from('media')->whereColumn($fk, 'media_objects.id'));
        }
        foreach ($unreferenced->lazyById() as $object) {
            $this->drift('unreferenced object', $object->id);
        }

        // Stream listings in pages. Only inventory namespaces managed here:
        // HLS, mappings, transcode signals and worker-owned keys are external.
        $prefixes = array_filter([MediaObjectKeys::prefix(), config('media.reviewed_key_prefix'), 'posters', 'moments/provisional', MediaObject::VERIFIED_PREFIX]);
        foreach ($disks as $disk) {
            $seen = [];
            foreach ($prefixes as $prefix) {
                $prefix = trim($prefix, '/').'/';
                foreach ($seen as $parent) {
                    if (str_starts_with($prefix, $parent)) {
                        continue 2;
                    }
                }
                $seen[] = $prefix;
                $batch = [];
                foreach (Storage::disk($disk)->getDriver()->listContents($prefix, true) as $entry) {
                    if ($entry->isFile()) {
                        $batch[] = MediaObject::locator($disk, $entry->path());
                        if (count($batch) >= 250) {
                            $this->checkListing($batch);
                            $batch = [];
                        }
                    }
                }
                $this->checkListing($batch);
            }
        }

        $this->info("Media object discrepancies: {$this->issues}");

        return $this->issues === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param list<string> $locators */
    private function checkListing(array $locators): void
    {
        $registered = MediaObject::whereIn('locator', $locators)->whereNull('retired_at')->pluck('locator')->all();
        foreach (array_diff($locators, $registered) as $locator) {
            $this->drift('unregistered stored key', $locator);
        }
    }

    private function drift(string $reason, int|string $id, string $column = ''): void
    {
        $this->issues++;
        $this->warn(trim("$reason #$id $column"));
    }
}
