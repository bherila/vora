<?php

namespace App\Http\Requests\Admin;

use App\Services\Media\MediaProcessingRefresh;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Rows the review page is waiting on, bounded like a background refresh.
 */
class MediaProcessingStateRequest extends FormRequest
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
            'ids' => ['required', 'array', 'max:'.MediaProcessingRefresh::MAX_PER_REFRESH],
            'ids.*' => ['integer', 'min:1'],
        ];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_values(array_map('intval', (array) $this->validated('ids')));
    }
}
