<?php

namespace App\Http\Requests\Chat;

use Illuminate\Foundation\Http\FormRequest;

class ListChatConversationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isApproved() === true && $this->user()?->isActive() === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'cursor' => ['nullable', 'string', 'max:2048'],
            // One of the viewer's own Event uploads: each conversation then says
            // whether the other person can see that Event (see ChatController::index).
            'media' => ['nullable', 'string', 'ulid'],
        ];
    }
}
