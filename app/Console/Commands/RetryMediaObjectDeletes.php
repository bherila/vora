<?php

namespace App\Console\Commands;

use App\Jobs\DeleteMediaObject;
use App\Models\MediaObject;
use App\Services\Media\MediaObjectService;
use Illuminate\Console\Command;

final class RetryMediaObjectDeletes extends Command
{
    protected $signature = 'media:retry-object-deletes {--limit=200}';

    protected $description = 'Drain committed media deletes, including expired PUT reservations and storage retries.';

    public function handle(MediaObjectService $objects): int
    {
        $ids = MediaObject::where('delete_after', '<=', now())->orderBy('delete_after')->orderBy('id')
            ->limit(max(1, min(1000, (int) $this->option('limit'))))->pluck('id');
        foreach ($ids as $id) {
            (new DeleteMediaObject($id))->handle($objects);
        }

        return self::SUCCESS;
    }
}
