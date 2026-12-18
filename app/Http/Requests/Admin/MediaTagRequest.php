<?php

namespace App\Http\Requests\Admin;

use App\Models\MediaTag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class MediaTagRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        if (is_string($name) && mb_strlen($name) <= 40) {
            $this->merge(['name' => Str::squish($name), 'slug' => Str::slug($name)]);
        } else {
            $this->merge(['slug' => null]);
        }
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40'],
            'slug' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9-]*$/D', Rule::notIn(['all', 'community', MediaTag::OFFICIAL]), Rule::unique('media_tags', 'slug')->ignore($this->route('mediaTag'))],
            'promoted' => ['required', 'boolean'],
        ];
    }
}
