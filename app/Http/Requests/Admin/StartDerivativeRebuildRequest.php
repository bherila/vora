<?php

namespace App\Http\Requests\Admin;

use App\Enums\MediaDerivativeKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartDerivativeRebuildRequest extends FormRequest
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
            'kind' => ['required', 'string', Rule::enum(MediaDerivativeKind::class)],
        ];
    }

    public function kind(): MediaDerivativeKind
    {
        return MediaDerivativeKind::from((string) $this->validated('kind'));
    }
}
