<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

final class StoreGroupInviteLinkRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'label' => ['nullable', 'string', 'max:80'],
            'max_uses' => ['required', 'integer', 'between:1,500'],
            'expires_in_days' => ['sometimes', 'integer', 'between:1,90'],
            'grants_admin' => ['missing'],
            'payload' => ['missing'],
            'code' => ['missing'],
        ];
    }
}
