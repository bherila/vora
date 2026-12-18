<?php

namespace App\Http\Requests\Uploads;

use App\Enums\UploadReminderState;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The page's report for one batch while upload reminders are on for this
 * device: a state and two counts, never names, paths, destinations or URLs.
 * `progress` is the sum of per-file percentages, so it can only grow while
 * bytes move; `seq` orders one page's reports.
 */
class UploadReminderSignalRequest extends FormRequest
{
    /** Files one batch can report; far above any real selection. */
    public const MAX_FILES = 100_000;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'endpoint' => ['required', 'string', 'url', 'max:500'],
            'state' => ['required', 'string', Rule::enum(UploadReminderState::class)],
            'remaining' => ['required', 'integer', 'min:0', 'max:'.self::MAX_FILES],
            'progress' => ['required', 'integer', 'min:0', 'max:'.(self::MAX_FILES * 100)],
            // A JavaScript safe integer: the page uses a millisecond clock.
            'seq' => ['required', 'integer', 'min:1', 'max:9007199254740991'],
        ];
    }

    /** @return array{endpoint: string, state: string, remaining: int, progress: int, seq: int} */
    public function report(): array
    {
        return [
            'endpoint' => (string) $this->validated('endpoint'),
            'state' => (string) $this->validated('state'),
            'remaining' => (int) $this->validated('remaining'),
            'progress' => (int) $this->validated('progress'),
            'seq' => (int) $this->validated('seq'),
        ];
    }
}
