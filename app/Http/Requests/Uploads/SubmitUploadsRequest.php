<?php

namespace App\Http\Requests\Uploads;

use App\Enums\Audience;
use App\Enums\RestrictionCapability;
use App\Enums\UploadDestinationKind;
use App\Http\Requests\Concerns\ValidatesAudience;
use App\Models\Character;
use App\Models\User;
use App\Rules\AllExist;
use App\Rules\PersonasEnabled;
use App\Services\Moderation\RestrictionGate;
use App\Services\Uploads\Destinations\UploadDestinations;
use App\Services\Uploads\UploadDestination;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Submit (POST /api/uploads/commit): send up to 100 of the owner's uploads to
 * one destination with the privacy chosen for it. A batch larger than that is
 * submitted in several calls sharing `upload_batch`, each with its own
 * `request_id`. Fields a destination does not take (its strategy's
 * allowedFields()) are refused: profile privacy fields for any other one.
 */
class SubmitUploadsRequest extends FormRequest
{
    use ValidatesAudience;

    public const MAX_MEDIA = 100;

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
            // This call's idempotency key; a retry sends the same one.
            'request_id' => ['required', 'uuid'],
            // The upload session; every call of one batch sends the same one.
            'upload_batch' => ['required', 'uuid'],
            'destination' => ['required', 'array:kind,ulid,confirm_shared'],
            'destination.kind' => ['required', 'string', Rule::in(UploadDestinationKind::values())],
            'destination.ulid' => UploadDestinations::ulidRules(),
            // A shared collection shows its items to its members whatever the
            // item's own privacy, so the client must have said so.
            'destination.confirm_shared' => ['sometimes', 'boolean'],
            'media_ulids' => ['required', 'list', 'min:1', 'max:'.self::MAX_MEDIA],
            'media_ulids.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'character_id' => ['nullable', 'integer', new PersonasEnabled, Rule::exists('characters', 'id')->where('user_id', $this->user()?->id)],
            ...$this->audienceRules(['nullable']),
            'interest_ids' => ['nullable', 'array', 'max:100', new AllExist('interests')],
            'interest_ids.*' => ['integer', 'distinct'],
            'announce' => ['sometimes', 'boolean'],
            // Per-file opt-in to change the privacy of media already on the
            // profile, with the privacy the client showed (compare-and-set).
            'privacy_edits' => ['sometimes', 'list', 'max:'.self::MAX_MEDIA],
            'privacy_edits.*' => ['required', 'array:ulid,expected'],
            'privacy_edits.*.ulid' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'privacy_edits.*.expected' => ['required', 'array:audience,discoverable,member_ids'],
            'privacy_edits.*.expected.audience' => ['required', 'string', Rule::in(Audience::values())],
            'privacy_edits.*.expected.discoverable' => ['required', 'boolean'],
            'privacy_edits.*.expected.member_ids' => ['present', 'list', 'max:'.self::MAX_AUDIENCE_USERS],
            'privacy_edits.*.expected.member_ids.*' => ['integer'],
        ];
    }

    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // Each destination's strategy names the destination-specific fields it takes.
            $allowed = UploadDestinations::for(UploadDestinationKind::from((string) $this->input('destination.kind')))->allowedFields();
            foreach (array_diff(UploadDestinations::KIND_FIELDS, $allowed) as $field) {
                if ($this->has($field)) {
                    $validator->errors()->add($field, 'Only a '.implode(' or ', UploadDestinations::kindsAllowing($field)).' destination takes this field.');
                }
            }
            if (! $this->isProfile()) {
                return;
            }
            if ($this->input('character_id') === null) {
                if (! $this->filled('audience')) {
                    $validator->errors()->add('audience', 'Choose who can see these files.');
                }
                $this->validateSpecificAudienceMembersAreMutuals($validator);
            } elseif ($this->has('privacy_edits')) {
                $validator->errors()->add('privacy_edits', 'Persona media follows the persona\'s privacy. Leave it unchanged.');
            }
            $ulids = array_map('strtoupper', (array) $this->input('media_ulids', []));
            foreach ((array) $this->input('privacy_edits', []) as $index => $edit) {
                if (! in_array(strtoupper((string) ($edit['ulid'] ?? '')), $ulids, true)) {
                    $validator->errors()->add('privacy_edits.'.$index.'.ulid', 'Only a file in this Submit can take a privacy edit.');
                }
            }
        });
    }

    public function isProfile(): bool
    {
        return $this->input('destination.kind') === UploadDestinationKind::Profile->value;
    }

    /** The final destination, resolved for the caller (404 when not theirs to use). */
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

    public function confirmsSharedCollection(): bool
    {
        return (bool) $this->validated('destination.confirm_shared', false);
    }

    public function batch(): string
    {
        return strtolower((string) $this->validated('upload_batch'));
    }

    public function requestId(): string
    {
        return strtolower((string) $this->validated('request_id'));
    }

    /** @return list<string> */
    public function mediaUlids(): array
    {
        return array_values(array_map(fn (mixed $ulid): string => strtoupper((string) $ulid), (array) $this->validated('media_ulids')));
    }

    public function character(): ?Character
    {
        $id = $this->validated('character_id');

        return $id === null ? null : Character::query()->with('audienceMembers')
            ->where('user_id', $this->user()?->id)->lockForUpdate()->findOrFail((int) $id);
    }

    /** @return list<int> */
    public function interestIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('interest_ids', [])));
    }

    public function announce(): bool
    {
        return (bool) $this->validated('announce', true);
    }

    /**
     * The opted-in privacy edits: the privacy each file showed, by ulid.
     *
     * @return array<string, array{audience: string, discoverable: bool, member_ids: list<int>}>
     */
    public function privacyEdits(): array
    {
        $edits = [];
        foreach ((array) $this->validated('privacy_edits', []) as $edit) {
            $members = array_map('intval', (array) $edit['expected']['member_ids']);
            sort($members);
            $edits[strtoupper((string) $edit['ulid'])] = [
                'audience' => (string) $edit['expected']['audience'],
                'discoverable' => (bool) $edit['expected']['discoverable'],
                'member_ids' => array_values(array_unique($members)),
            ];
        }

        return $edits;
    }

    /** A hash of this call's input, so a request id reused for something else is refused. */
    public function fingerprint(): string
    {
        $input = $this->validated();
        unset($input['request_id']);
        $input['media_ulids'] = $this->mediaUlids();
        $input['upload_batch'] = $this->batch();

        return hash('sha256', (string) json_encode(self::sortKeys($input)));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? self::sortKeys($item) : $item, $value);
    }
}
