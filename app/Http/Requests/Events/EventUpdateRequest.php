<?php

namespace App\Http\Requests\Events;

use App\Enums\EventOriginalDownloads;
use App\Enums\EventVisibility;
use App\Models\Event;
use App\Services\Events\EventCaptureWindow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class EventUpdateRequest extends FormRequest
{
    public static function windowNeedsDates(): string
    {
        return __('Set both a start and an end to accept only photos and videos taken during the Event.');
    }

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => [...($this->isMethod('post') ? [] : ['sometimes']), 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'visibility' => ['sometimes', Rule::enum(EventVisibility::class)],
            'timezone' => ['sometimes', 'timezone:all'],
            'discussions_enabled' => ['sometimes', 'boolean'],
            'original_downloads' => ['sometimes', Rule::enum(EventOriginalDownloads::class)],
            'starts_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:1990-01-01', 'before_or_equal:2100-12-31'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:1990-01-01', 'before_or_equal:2100-12-31'],
            // Null turns the capture-time rule off (EventCaptureWindow).
            'capture_window_hours' => ['sometimes', 'nullable', 'integer', 'between:0,'.EventCaptureWindow::MAX_HOURS],
            'member_ids' => ['sometimes', 'array', 'max:1000'],
            // EventAdminController checks eligibility for additions under lock.
            // Current members may stay even if they no longer qualify.
            'host_ids' => ['sometimes', 'array', 'max:20'],
            // Hosts are guests too, so adding one follows the same rule.
            'host_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->whereNull('deleted_at')],
            'member_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->whereNull('deleted_at')],
            // The guest list the form was loaded with. Without it, member_ids replaces the list.
            // More than member_ids allows, so that a longer list can be shortened.
            'known_member_ids' => ['sometimes', 'array', 'max:5000'],
            'known_member_ids.*' => ['integer', 'distinct'],
        ];
    }

    /** @return array<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['starts_at', 'ends_at', 'capture_window_hours'])) {
                return;
            }
            $event = $this->route('event');
            $start = $this->input('starts_at', $event instanceof Event ? $event->starts_at : null);
            $end = $this->input('ends_at', $event instanceof Event ? $event->ends_at : null);
            if ($start !== null && $end !== null && CarbonImmutable::parse($end)->lt(CarbonImmutable::parse($start))) {
                $validator->errors()->add('ends_at', __('The end must be after the start.'));
            }
            $window = $this->input('capture_window_hours', $event instanceof Event ? $event->capture_window_hours : null);
            if ($window !== null && ($start === null || $end === null)) {
                $validator->errors()->add('capture_window_hours', self::windowNeedsDates());
            }
        }];
    }
}
