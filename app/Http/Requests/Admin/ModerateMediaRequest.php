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
        $grid = $this->boolean('pending_event_review');
        $batch = $this->boolean('pending_event_photo');
        $actions = match (true) {
            $batch => ['approve'],
            $grid => ['approve', 'reject'],
            default => ['approve', 'reject', 'hide', 'restore', 'keep_hidden'],
        };

        return [
            'action' => ['required', Rule::in($actions)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'pending_event_photo' => ['sometimes', 'boolean'],
            'pending_event_review' => ['sometimes', 'boolean'],
            // Grid decisions apply only to the version that was selected.
            'review_version' => [Rule::requiredIf($grid || $batch || in_array($this->input('action'), ['hide', 'restore', 'keep_hidden'], true)), 'nullable', 'string', 'max:64'],
        ];
    }
}
