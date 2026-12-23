<?php

namespace App\Http\Requests\Hidden;

use Illuminate\Foundation\Http\FormRequest;

/** Whether the viewer can see each item is decided in the controller. */
class HideSelectionRequest extends FormRequest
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
            'ulids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'ulids.*' => ['required', 'ulid', 'distinct:strict'],
        ];
    }
}
