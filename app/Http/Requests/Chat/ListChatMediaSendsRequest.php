<?php

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The sender's own chat sends of one media item. The media ulid is a route
 * parameter constrained by whereUlid, so there is no other input to accept.
 */
class ListChatMediaSendsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isApproved() === true && $this->user()?->isActive() === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['cursor' => ['nullable', 'string', 'max:2048']];
    }
}
