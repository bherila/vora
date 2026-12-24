<?php

namespace App\Services\Uploads;

use App\Enums\UploadDestinationKind;
use App\Models\UploadBatch;
use App\Models\UploadSubmitRequest;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The server's record of each upload session and its destination. Callers
 * hold the account lock, so two requests of one batch never race to create it.
 */
class UploadBatches
{
    /**
     * A reservation can start before an event change and arrive afterwards.
     * Validate its own event at reserve time, but never let it overwrite a
     * choice. Only the explicit picker action and Submit may change events.
     */
    public function reserve(User $lockedUser, string $batch, ?UploadDestination $destination): UploadBatch
    {
        $existing = $this->find($lockedUser, $batch);
        if ($existing === null) {
            return $this->create($lockedUser, $batch, $destination);
        }
        abort_if($existing->discarded === true, 409, __('This upload was discarded. Start a new batch.'));
        // A reserve already in flight must not erase a choice made meanwhile.
        if ($destination === null) {
            return $existing;
        }
        if ($existing->destination_kind === null) {
            $existing->forceFill($destination->batchAttributes())->save();

            return $existing;
        }
        if ($existing->destination_kind === UploadDestinationKind::Event && $destination->kind === UploadDestinationKind::Event) {
            return $existing;
        }
        if (! $destination->isBatchDestination($existing)) {
            throw ValidationException::withMessages([
                'destination' => __('This upload batch is for another destination. Start a new batch to upload somewhere else.'),
            ]);
        }

        return $existing;
    }

    /** A stop can reach the account lock before the first reservation. */
    public function discard(User $lockedUser, string $batch): void
    {
        $record = $this->find($lockedUser, $batch) ?? new UploadBatch(['batch' => strtolower($batch)]);
        $record->forceFill(['user_id' => $lockedUser->id, 'discarded' => true])->save();
    }

    /** Called after authorizing and locking the new destination under the account lock. */
    public function choose(User $lockedUser, string $batch, UploadDestination $destination): void
    {
        $existing = $this->find($lockedUser, $batch);
        abort_unless($existing instanceof UploadBatch, 404);
        if ($destination->isBatchDestination($existing)) {
            return;
        }
        if ($existing->destination_kind !== null && ($existing->destination_kind !== UploadDestinationKind::Event
            || $destination->kind !== UploadDestinationKind::Event)) {
            throw ValidationException::withMessages(['destination' => __('This batch cannot switch destination types.')]);
        }
        // A slow picker request must not rewrite a completed or partial Submit.
        abort_if(UploadSubmitRequest::query()->where('user_id', $lockedUser->id)->where('batch', $existing->batch)->exists(), 409);
        $existing->forceFill($destination->batchAttributes())->save();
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
