<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AdminUpholdAppealRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Names the appeal the administrator read (User::appealVersion()).
            'appeal_version' => ['required', 'string', 'size:64'],
            // For administrators only; the person never sees it.
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
