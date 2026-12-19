<?php

namespace App\Http\Requests\Media;

use App\Services\Media\ShareLinkService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMediaShareLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'include_preview' => ['sometimes', 'boolean'],
            'include_live' => ['sometimes', 'boolean'],
            'expires_in_days' => ['required', 'integer', Rule::in(ShareLinkService::EXPIRY_DAYS)],
        ];
    }
}
