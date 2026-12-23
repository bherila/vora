<?php

namespace App\Http\Requests\Hidden;

use Illuminate\Foundation\Http\FormRequest;

/** Names the hides one selection made. Another person's are left alone. */
class UnhideSelectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->isApproved() && $user->canLogin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'hides' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'hides.*' => ['required', 'ulid', 'distinct:strict'],
        ];
    }
}
