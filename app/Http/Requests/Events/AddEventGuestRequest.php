<?php

namespace App\Http\Requests\Events;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class AddEventGuestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-event', $this->route('event'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['email' => ['required', 'string', 'email', 'max:255']];
    }
}
