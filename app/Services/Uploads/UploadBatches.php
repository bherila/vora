<?php

namespace App\Services\Uploads;

use App\Models\UploadBatch;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The server's record of each upload session and its destination. Callers
 * hold the account lock, so two requests of one batch never race to create it.
 */
class UploadBatches
{
    /**
     * Record a private upload's batch with its intended destination. A batch
     * has one destination: reserving into it for another one is refused.
     */
    public function reserve(User $lockedUser, string $batch, ?UploadDestination $destination): UploadBatch
    {
        $existing = $this->find($lockedUser, $batch);
        if ($existing === null) {
            return $this->create($lockedUser, $batch, $destination);
        }
        // A reserve already in flight must not erase a choice made meanwhile.
        if ($destination === null) {
            return $existing;
        }
        if ($existing->destination_kind === null) {
            $existing->forceFill($destination->batchAttributes())->save();

            return $existing;
        }
        if (! $destination->isBatchDestination($existing)) {
            throw ValidationException::withMessages([
                'destination' => 'This upload batch is for another destination. Start a new batch to upload somewhere else.',
            ]);
        }

        return $existing;
    }

    /** Submit records where the batch finally went, which may differ from where it was meant to go. */
    public function settle(User $lockedUser, string $batch, UploadDestination $destination): UploadBatch
    {
        $existing = $this->find($lockedUser, $batch);
        if ($existing === null) {
            return $this->create($lockedUser, $batch, $destination);
        }
        $existing->forceFill($destination->batchAttributes())->save();

        return $existing;
    }

    public function find(User $user, string $batch): ?UploadBatch
    {
        return UploadBatch::query()->where('user_id', $user->id)->where('batch', strtolower($batch))->first();
    }

    private function create(User $lockedUser, string $batch, ?UploadDestination $destination): UploadBatch
    {
        $record = new UploadBatch(['batch' => strtolower($batch)]);
        $record->forceFill(['user_id' => $lockedUser->id, ...($destination?->batchAttributes() ?? ['destination_kind' => null])])->save();

        return $record;
    }
}
