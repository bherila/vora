<?php

namespace App\Http\Requests\Uploads;

use App\Enums\RestrictionCapability;
use App\Enums\UploadDestinationKind;
use App\Services\Moderation\RestrictionGate;
use App\Services\Uploads\Destinations\UploadDestinations;
use App\Services\Uploads\UploadDestination;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ChooseBatchDestinationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->isApproved() && $user->canLogin()
            && ! app(RestrictionGate::class)->denies($user, RestrictionCapability::MediaUpload);
    }

    public function rules(): array
    {
        return [
            'destination' => ['required', 'array:kind,ulid'],
            'destination.kind' => ['required', 'string', Rule::in(UploadDestinationKind::values())],
            'destination.ulid' => UploadDestinations::ulidRules(),
        ];
    }

    public function destination(): UploadDestination
    {
        return UploadDestination::resolve($this->user(),
            UploadDestinationKind::from($this->validated('destination.kind')), $this->validated('destination.ulid'));
    }
}
