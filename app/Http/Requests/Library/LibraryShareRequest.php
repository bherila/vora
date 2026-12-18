<?php

namespace App\Http\Requests\Library;

use App\Enums\SiteFeature;
use App\Models\User;
use App\Services\Events\EventAttendeeDirectory;
use App\Support\InstanceFeatures;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LibraryShareRequest extends FormRequest
{
    /** @var array<int, true>|null recipients this owner may keep or add */
    private ?array $allowed = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'user_ids' => ['present', 'array', 'max:100'],
            'user_ids.*' => ['bail', 'integer', 'distinct', Rule::notIn([$this->user()?->id]),
                Rule::exists('users', 'id')->whereNotNull('approved_at')->whereNull('deleted_at')
                    ->whereNull('deactivated_at')->whereNull('banned_at')->where('is_disabled', false),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! isset($this->allowedRecipients()[(int) $value])) {
                        // The same answer as an id that does not exist.
                        $fail(__('validation.exists'));
                    }
                }],
        ];
    }

    /**
     * Who the owner may share with. With personal galleries on, recipients
     * come from the People directory, whose own rules apply. Otherwise a new
     * recipient must be an Event attendee the owner can discover. A recipient
     * the owner already shares with stays, even if no longer discoverable.
     *
     * @return array<int, true>
     */
    private function allowedRecipients(): array
    {
        if ($this->allowed !== null) {
            return $this->allowed;
        }
        $ids = [];
        foreach ((array) $this->input('user_ids', []) as $id) {
            $id = filter_var($id, FILTER_VALIDATE_INT);
            if (is_int($id)) {
                $ids[] = $id;
            }
        }
        $owner = $this->user();
        if (InstanceFeatures::enabled(SiteFeature::Galleries) || ! $owner instanceof User || $ids === []) {
            return $this->allowed = array_fill_keys($ids, true);
        }
        $target = str_contains($this->route()?->uri() ?? '', 'collections/')
            ? $owner->libraryCollections()->where('ulid', (string) $this->route('ulid'))->first()
            : $owner->libraryItems()->where('ulid', (string) $this->route('ulid'))->first();
        $existing = $target?->members()->whereKey($ids)->pluck('users.id')->all() ?? [];
        $discoverable = app(EventAttendeeDirectory::class)->discoverableBy(User::query()->whereKey($ids), $owner)->pluck('users.id')->all();

        return $this->allowed = array_fill_keys(array_map(intval(...), [...$existing, ...$discoverable]), true);
    }
}
