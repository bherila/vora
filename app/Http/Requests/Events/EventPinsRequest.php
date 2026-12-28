<?php

namespace App\Http\Requests\Events;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EventPinsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-event', $this->route('event'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(['pin', 'unpin', 'reorder'])],
            // More than an Event can hold, so pinning a larger selection
            // still gets the answer that names the limit.
            'files' => ['bail', 'required', 'list', 'min:1', 'max:50'],
            'files.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
        ];
    }

    /** @return list<string> ULIDs as they are stored; the rule also accepts lower case. */
    public function files(): array
    {
        return array_map(strtoupper(...), $this->validated('files'));
    }
}
