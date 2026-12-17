<?php

namespace App\Http\Requests\Uploads;

use App\Enums\RestrictionCapability;
use App\Enums\UploadDestinationKind;
use App\Models\User;
use App\Services\Moderation\RestrictionGate;
use App\Services\Uploads\Destinations\UploadDestinations;
use App\Services\Uploads\UploadDestination;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The private upload page's selection check: which hashes the owner already
 * has in the intended destination (or not submitted yet), and their own
 * matching uploads with whether Submit can include them.
 */
class CheckPrivateUploadDuplicatesRequest extends FormRequest
{
    private ?UploadDestination $destination = null;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->isApproved() && $user->canLogin()
            && ! app(RestrictionGate::class)->denies($user, RestrictionCapability::MediaUpload);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'hashes' => ['required_without:draft_ulids', 'prohibits:draft_ulids', 'list', 'min:1', 'max:100'],
            'draft_ulids' => ['sometimes', 'required', 'list', 'min:1', 'max:100', 'prohibited_unless:destination.kind,event'],
            'draft_ulids.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'hashes.*' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'destination' => ['nullable', 'array:kind,ulid', 'required_array_keys:kind'],
            'destination.kind' => ['required_with:destination', 'string', Rule::in(UploadDestinationKind::values())],
            'destination.ulid' => UploadDestinations::ulidRules(),
            // The identity a profile Submit would post as (null: the account).
            'character_id' => ['nullable', 'integer', UploadDestinations::fieldRule('character_id'),
                Rule::exists('characters', 'id')->where('user_id', $this->user()?->id)],
        ];
    }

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

    /** @return list<string> */
    public function hashes(): array
    {
        return array_values(array_unique(array_map('strval', (array) $this->validated('hashes'))));
    }

    public function characterId(): ?int
    {
        $id = $this->validated('character_id');

        return $id === null ? null : (int) $id;
    }
}
