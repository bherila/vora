<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** The exact length of the JPEG the browser built; the PUT is signed for it. */
class SignDerivativeUploadRequest extends FormRequest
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
            // The derivative's own limit is checked against its kind too.
            'size' => ['required', 'integer', 'min:1', 'max:'.(int) config('media.thumbnail.max_bytes')],
        ];
    }

    public function size(): int
    {
        return (int) $this->validated('size');
    }
}
