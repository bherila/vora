<?php

namespace App\Http\Requests\Hidden;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Whether the viewer can see the item at all is decided in the controller. */
class StoreHiddenItemRequest extends FormRequest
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
            'media' => ['required', 'string', 'ulid'],
            // One version, or the photo with all its versions.
            'scope' => ['required', Rule::in(['version', 'photo'])],
        ];
    }
}
