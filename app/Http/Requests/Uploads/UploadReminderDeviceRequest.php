<?php

namespace App\Http\Requests\Uploads;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Read or change upload reminders for this device, named by its push
 * subscription endpoint. Only the caller's own subscription is ever matched.
 * Reading without an endpoint (no subscription yet) returns the push key.
 */
class UploadReminderDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'endpoint' => [$this->isMethod('GET') ? 'nullable' : 'required', 'string', 'url', 'max:500'],
            'enabled' => [$this->isMethod('GET') ? 'prohibited' : 'required', 'boolean'],
        ];
    }

    public function endpoint(): ?string
    {
        $endpoint = $this->validated('endpoint');

        return is_string($endpoint) && $endpoint !== '' ? $endpoint : null;
    }
}
