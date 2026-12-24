<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FiltersByAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** A date range (UTC days) for media view and download totals; at most a year. */
class AdminMediaStatsRequest extends FormRequest
{
    use FiltersByAccount;

    public const MAX_DAYS = 366;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before_or_equal:tomorrow'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before_or_equal:tomorrow'],
            'sort' => ['sometimes', 'string', Rule::in(['views', 'downloads', 'bytes'])],
            // Only this account's uploads.
            'user_id' => $this->accountRules(),
        ];
    }

    /** @return array{0: string, 1: string} The first and last day, inclusive, capped at MAX_DAYS. */
    public function range(): array
    {
        $to = Carbon::parse($this->validated('to') ?? now()->utc()->toDateString());
        $from = Carbon::parse($this->validated('from') ?? $to->copy()->subDays(29)->toDateString());
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            $from = $to->copy()->subDays(self::MAX_DAYS - 1);
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    public function sort(): string
    {
        return (string) ($this->validated('sort') ?? 'views');
    }
}
