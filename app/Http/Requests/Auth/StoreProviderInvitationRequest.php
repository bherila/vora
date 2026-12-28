<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Services\Auth\ApplicationAdministrators;
use App\Services\Auth\ProviderInvitationService;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

class StoreProviderInvitationRequest extends FormRequest
{
    /** Only an eligible administrator may send the administrator choice at all, whatever its value. */
    public function authorize(ApplicationAdministrators $administrators): Response
    {
        $user = $this->user();

        return ! $this->has('grants_admin') || ($user instanceof User && $administrators->eligible($user))
            ? Response::allow() : Response::deny(ProviderInvitationService::administratorsOnly());
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'grants_admin' => ['sometimes', 'boolean'],
        ];
    }
}
