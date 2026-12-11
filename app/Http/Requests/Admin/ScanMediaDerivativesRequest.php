<?php

namespace App\Http\Requests\Admin;

use App\Enums\MediaDerivativeKind;
use App\Enums\MediaType;
use App\Services\Media\MediaDerivativeScanner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One bounded batch of the derivative scan: rows after `cursor`, at most `limit`. */
class ScanMediaDerivativesRequest extends FormRequest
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
            'kind' => ['sometimes', 'string', Rule::enum(MediaDerivativeKind::class)],
            'type' => ['sometimes', 'nullable', 'string', Rule::enum(MediaType::class)],
            'cursor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.PHP_INT_MAX],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.MediaDerivativeScanner::MAX_BATCH],
        ];
    }

    public function kind(): MediaDerivativeKind
    {
        return MediaDerivativeKind::from((string) $this->validated('kind', MediaDerivativeKind::Thumbnail->value));
    }

    public function mediaType(): ?MediaType
    {
        $type = $this->validated('type');

        return is_string($type) ? MediaType::from($type) : null;
    }

    public function cursor(): ?int
    {
        $cursor = $this->validated('cursor');

        return $cursor === null ? null : (int) $cursor;
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', MediaDerivativeScanner::DEFAULT_BATCH);
    }
}
