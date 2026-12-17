<?php

namespace App\Console\Commands;

use App\Services\Media\PhotoVersionGroups;
use Illuminate\Console\Command;

/**
 * Photos shared before versions grouped across uploaders have no version
 * group: each joins one here, oldest first, exactly as on approval
 * ({@see PhotoVersionGroups}). Idempotent and bounded per run; a photo that
 * already has a group is never changed.
 */
class GroupPhotoVersions extends Command
{
    protected $signature = 'media:group-photo-versions
        {--limit=1000 : Photos to group this run}';

    protected $description = 'Group shared photos from different uploaders that are versions of one another.';

    public function handle(PhotoVersionGroups $groups): int
    {
        $limit = min(1000, max(1, (int) $this->option('limit')));
        $grouped = $groups->processPending($limit);
        $this->info("Grouped {$grouped} photo(s).");

        return self::SUCCESS;
    }
}
