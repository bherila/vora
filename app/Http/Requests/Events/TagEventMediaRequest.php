<?php

namespace App\Http\Requests\Events;

use Illuminate\Validation\Rule;

final class TagEventMediaRequest extends EventMediaRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true && parent::authorize();
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'review' => ['prohibited'],
            'scope' => ['required', Rule::in(['selected', 'matching'])],
            'files' => ['required_if:scope,selected', 'prohibited_if:scope,matching', 'list', 'min:1', 'max:1000'],
            'files.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'action' => ['required', Rule::in(['add', 'remove'])],
            'label' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/D'],
            'confirmation' => ['sometimes', 'string', 'size:48', 'alpha_num:ascii'],
            'proposal' => ['sometimes', 'string', 'size:48', 'alpha_num:ascii'],
        ];
    }
}
