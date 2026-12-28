<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Services\Auth\ApplicationAdministrators;
use App\Services\Auth\ProviderInvitationService;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;

class UpdateInvitationAdministratorRequest extends FormRequest
{
    public function authorize(ApplicationAdministrators $administrators): Response
    {
        $user = $this->user();

        return $user instanceof User && $administrators->eligible($user)
            ? Response::allow() : Response::deny(ProviderInvitationService::administratorsOnly());
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'grants_admin' => ['required', 'boolean'],
        ];
    }
}
