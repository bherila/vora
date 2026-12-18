<?php

namespace App\Http\Requests\Uploads;

use App\Enums\UploadDestinationKind;
use App\Http\Requests\Media\StoreMediaRequest;
use App\Models\User;
use App\Rules\SourcePath;
use App\Services\Uploads\Destinations\UploadDestinations;
use App\Services\Uploads\UploadDestination;
use Illuminate\Validation\Rule;

/**
 * Reserve an upload that stays private until Submit
 * (docs/media/upload-draft-review.md). Only the bytes and what the browser
 * read from them are accepted; privacy is forced to "Only me" and nothing
 * that would publish, list, announce or attach it is. The intended
 * destination sets the duplicate scope and is recorded on the upload batch.
 * The capture time is kept as sent, whatever the destination; only Submit to
 * an Event interprets it, in that Event's time zone.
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
            'chat_conversation' => ['sometimes', 'ulid', 'prohibits:destination'],
            'upload_request_id' => ['sometimes', 'uuid'],
            'upload_batch' => ['required', 'uuid'],
            'destination' => ['nullable', 'array:kind,ulid', 'required_array_keys:kind'],
            'destination.kind' => ['required_with:destination', 'string', Rule::in(UploadDestinationKind::values())],
            'destination.ulid' => UploadDestinations::ulidRules(),
            ...self::captureRules(),
            // Where the file sat in the folder its owner chose; only for a
            // file picked or dropped with its folder. Uploader-only
            // (MediaPresenter::uploaderOnly()); the bounds are SourcePath's.
            'source_path' => ['sometimes', 'nullable', 'string', 'max:'.SourcePath::MAX_CHARACTERS, new SourcePath],
        ];
    }

    /** The intended destination, resolved for the caller (404 when not theirs to use). */
    public function destination(): ?UploadDestination
    {
        if ($this->validated('destination') === null) {
            return null;
        }
        $user = $this->user();
        assert($user instanceof User);

        return $this->destination ??= UploadDestination::resolve(
            $user,
            UploadDestinationKind::from((string) $this->validated('destination.kind')),
            $this->validated('destination.ulid'),
        );
    }
}
