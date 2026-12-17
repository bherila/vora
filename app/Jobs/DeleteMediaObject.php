<?php

namespace App\Jobs;

use App\Services\Media\MediaObjectService;

final class DeleteMediaObject
{
    public bool $succeeded = false;

    public function __construct(public readonly int $id, private readonly bool $probe = false) {}

    public function handle(MediaObjectService $objects): void
    {
        try {
            $this->succeeded = $objects->runDelete($this->id, $this->probe);
        } catch (\Throwable $exception) {
            // The outbox entry remains due even if the database was unavailable.
            report($exception);
        }
    }
}
