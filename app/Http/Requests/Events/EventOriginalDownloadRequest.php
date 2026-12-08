<?php

namespace App\Http\Requests\Events;

use App\Enums\OriginalDownloadOverride;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EventOriginalDownloadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['mode' => ['required', Rule::enum(OriginalDownloadOverride::class)]];
    }
}
