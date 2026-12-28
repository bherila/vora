<?php

namespace App\Http\Requests\Events;

use App\Models\Event;
use App\Services\Events\EventAccess;
use App\Services\Events\GuestLinks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** Make or replace an Event's guest link. */
final class EventGuestLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && app(EventAccess::class)->canManage($this->user(), $this->event());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = CarbonImmutable::now($this->event()->timezone);

        return [
            'max_uses' => ['required', 'integer', 'between:1,'.GuestLinks::MAX_GUESTS],
            // The link on the organizer's page, which this ends; none if absent or null.
            'replaces' => ['sometimes', 'nullable', 'integer', 'min:1'],
            // The last day it works, in the Event's timezone.
            'last_day' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today->toDateString(), 'before_or_equal:'.$today->addYears(3)->toDateString()],
        ];
    }

    public function event(): Event
    {
        $event = $this->route('event');
        abort_unless($event instanceof Event, 404);

        return $event;
    }

    public function replaces(): ?int
    {
        $link = $this->validated('replaces');

        return $link === null ? null : (int) $link;
    }

    public function until(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->validated('last_day'), $this->event()->timezone)
            ->endOfDay()->startOfSecond()->utc();
    }
}
