<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Concerns\AcceptsOnlyItsFields;
use Illuminate\Foundation\Http\FormRequest;

/** A person's confirmation of the invitations an agent proposed. */
class ApplyAgentInvitationsRequest extends FormRequest
{
    use AcceptsOnlyItsFields;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->refuseOtherInput(['confirmation']);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['confirmation' => ['required', 'string', 'size:64']];
    }
}
