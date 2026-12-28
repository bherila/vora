<?php

namespace App\Http\Requests\Events;

use App\Services\Events\EventAccess;
use App\Support\InstanceFeatures;
use App\Support\VideoQuality;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class EventMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_if(! InstanceFeatures::enabled('favorites')
            && ($this->filled('favorites_of') || $this->boolean('featured')), 404);
        abort_if($this->boolean('review') && ! app(EventAccess::class)->managesAny($this->user()), 403);

        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'event_ulid' => ['required_with:title,from,to', 'nullable', 'ulid'],
            'title' => ['nullable', 'string', 'max:100'],
            'from' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:1990-01-01', 'before_or_equal:2100-12-31'],
            'to' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:1990-01-01', 'before_or_equal:2100-12-31'],
            'attendee_id' => ['nullable', 'integer', 'min:1'],
            'favorites_of' => ['nullable', 'integer', 'min:1'],
            'featured' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', 'string', Rule::in(['taken', 'recent'])],
            'review' => ['sometimes', 'boolean'],
            'source' => ['sometimes', Rule::in(['official', 'community'])],
            'tag' => ['sometimes', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/D'],
            'video' => ['sometimes', 'nullable', 'string', Rule::in(VideoQuality::FILTERS)],
        ];
    }

    /** @return array<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['from', 'to']) || ! $this->filled(['from', 'to'])) {
                return;
            }
            $from = CarbonImmutable::parse($this->input('from'));
            $to = CarbonImmutable::parse($this->input('to'));
            if ($to->lt($from)) {
                $validator->errors()->add('to', __('The end date must be on or after the start date.'));
            } elseif ($to->gte($from->addYearsNoOverflow(10))) {
                $validator->errors()->add('to', __('Choose a date range of ten years or less.'));
            }
        }];
    }
}
