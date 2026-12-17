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
        return ['upload_batch' => ['sometimes', 'nullable', 'uuid']];
    }

    public function batch(): ?string
    {
        $batch = $this->validated('upload_batch');

        return is_string($batch) ? strtolower($batch) : null;
    }
}
