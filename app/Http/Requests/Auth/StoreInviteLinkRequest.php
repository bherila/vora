<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class StoreInviteLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Whoever has a link can use it, so it can never make them an administrator: asking is
     * refused rather than ignored.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'grants_admin' => ['missing'],
        ];
    }
}
