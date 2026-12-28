<?php

namespace App\Http\Requests\Events;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A host's decision on an upload waiting in their Event. MediaReview authorizes it against the locked row. */
final class ReviewEventMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in($this->boolean('pending_event_photo') ? ['approve'] : ['approve', 'reject'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'pending_event_photo' => ['sometimes', 'boolean'],
            'pending_event_review' => ['sometimes', 'boolean'],
            'review_version' => ['required', 'string', 'max:64'],
        ];
    }
}
