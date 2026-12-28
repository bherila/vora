<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** One page of the photos missing a copy: those after `cursor`. */
class PhotoCopiesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['cursor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.PHP_INT_MAX]];
    }

    public function cursor(): ?int
    {
        $cursor = $this->validated('cursor');

        return $cursor === null ? null : (int) $cursor;
    }
}
