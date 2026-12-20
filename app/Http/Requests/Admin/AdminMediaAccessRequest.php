<?php

namespace App\Http\Requests\Admin;

use App\Services\Media\MediaAccessLog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Who viewed, played or downloaded one item, newest first. */
class AdminMediaAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['sometimes', 'nullable', 'string', Rule::in([
                MediaAccessLog::VIEW, MediaAccessLog::PLAY, MediaAccessLog::DOWNLOAD, MediaAccessLog::ARCHIVE_DOWNLOAD,
            ])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ];
    }
}
