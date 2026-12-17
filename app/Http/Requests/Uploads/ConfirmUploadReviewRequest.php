<?php

namespace App\Http\Requests\Uploads;

use Illuminate\Foundation\Http\FormRequest;

final class ConfirmUploadReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['confirmation' => ['required', 'string', 'size:64']];
    }

    protected function prepareForValidation(): void
    {
        // An approval cannot carry replacement files, access settings or a
        // confirmation value in the URL. The server owns the entire proposal.
        abort_if($this->query->count() !== 0 || array_diff(array_keys($this->all()), ['_token', 'confirmation']) !== [], 422);
    }
}
