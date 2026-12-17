<?php

namespace App\Http\Requests\Uploads;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Delete the caller's uploads that were never submitted: one batch when
 * `upload_batch` is given, otherwise all of them ("Delete all not submitted").
 * Submitted uploads are never touched.
 */
class DiscardUploadsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'upload_batch' => ['required_with:media_id,media_ids', 'uuid'],
            'media_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'media_ids' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:100', 'prohibits:media_id'],
            'media_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    public function batch(): ?string
    {
        $batch = $this->validated('upload_batch');

        return is_string($batch) ? strtolower($batch) : null;
    }
}
