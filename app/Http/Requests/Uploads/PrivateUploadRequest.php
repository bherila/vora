<?php

namespace App\Http\Requests\Uploads;

use App\Enums\UploadDestinationKind;
use App\Http\Requests\Media\StoreMediaRequest;
use App\Models\User;
use App\Services\Uploads\UploadDestination;
use Illuminate\Validation\Rule;

/**
 * Reserve an upload that stays private until Submit
 * (docs/media/upload-draft-review.md). Only the bytes and what the browser
 * read from them are accepted; privacy is forced to "Only me" and nothing
 * that would publish, list, announce or attach it is. The intended
 * destination sets the duplicate scope and is recorded on the upload batch.
 */
class PrivateUploadRequest extends StoreMediaRequest
{
    private ?UploadDestination $destination = null;

    protected function prepareForValidation(): void
    {
        // Overwrites whatever the client sent: the server alone decides.
        $this->merge(['audience' => 'specific', 'audience_user_ids' => [], 'discoverable' => false]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'character_id' => ['prohibited'], 'interest_ids' => ['prohibited'], 'announce' => ['prohibited'],
            'purpose' => ['prohibited'], 'event_id' => ['prohibited'], 'collection_ulid' => ['prohibited'],
            // The upload session: every file of one Submit shares it.
            'upload_batch' => ['required', 'uuid'],
            'destination' => ['required', 'array:kind,ulid'],
            'destination.kind' => ['required', 'string', Rule::in(UploadDestinationKind::values())],
            'destination.ulid' => ['nullable', 'required_if:destination.kind,event', 'prohibited_if:destination.kind,profile', 'ulid'],
            ...self::captureRules(),
        ];
    }

    /** The intended destination, resolved for the caller (404 when not theirs to use). */
    public function destination(): UploadDestination
    {
        $user = $this->user();
        assert($user instanceof User);

        return $this->destination ??= UploadDestination::resolve(
            $user,
            UploadDestinationKind::from((string) $this->validated('destination.kind')),
            $this->validated('destination.ulid'),
        );
    }
}
