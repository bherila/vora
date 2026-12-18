<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ModerateMediaRequest extends FormRequest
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
            'action' => ['required', Rule::in($this->boolean('pending_event_photo') ? ['approve'] : ['approve', 'reject', 'hide', 'restore', 'keep_hidden'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'pending_event_photo' => ['sometimes', 'boolean'],
            // The review page's version of the media; approval is refused if
            // the stored bytes it would publish have changed since.
            'review_version' => [Rule::requiredIf($this->boolean('pending_event_photo') || in_array($this->input('action'), ['hide', 'restore', 'keep_hidden'], true)), 'nullable', 'string', 'max:64'],
        ];
    }
}
