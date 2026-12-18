<?php

namespace App\Http\Requests\Media;

use App\Enums\MediaType;
use App\Http\Requests\Concerns\CapsArrayInput;
use App\Models\Interest;
use App\Services\Media\ExploreMediaListing;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The view state an Explore link carries: `?tab=stories&type=video&interests=3,7`.
 * The client keeps the same state in the URL (resources/js/explore/exploreUrlState.ts),
 * so the server-seeded first page matches what the page shows.
 *
 * A link is shared and bookmarked, so a bad value is dropped rather than
 * rejected: an unknown tab or type falls back to its default, and interests
 * keep only positive integer ids, de-duplicated and capped at the listing
 * APIs' own limit. Omitting `interests` means "the viewer's own interests";
 * `interests=` (present but empty) means "everything".
 */
class ExplorePageRequest extends FormRequest
{
    use CapsArrayInput;

    /** @var list<string> */
    public const TABS = ['media', 'stories', 'personas'];

    /** Matches ListMediaRequest's `interest_ids` `max:`, so a link can hold any selection the APIs accept. */
    public const MAX_INTERESTS = 100;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && $user->isApproved() && $user->canLogin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tab' => ['nullable', Rule::in(self::TABS)],
            'type' => ['nullable', Rule::in(MediaType::values())],
            'interest_ids' => ['nullable', 'array', 'max:'.self::MAX_INTERESTS],
            'interest_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    /**
     * Normalise the link's params so validation only ever sees clean values.
     * `interest_ids` (the listing filters' name) is derived from `interests`
     * alone, so a legacy `interest_ids[]` on the page URL is ignored.
     */
    protected function prepareForValidation(): void
    {
        $interests = $this->query('interests');

        $this->merge([
            'tab' => self::known($this->query('tab'), self::TABS),
            'type' => self::known($this->query('type'), MediaType::values()),
            'interest_ids' => is_string($interests) || ($interests === null && $this->query->has('interests'))
                ? self::parseInterestIds((string) $interests)
                : null,
        ]);
    }

    /**
     * The interests the link selects, or null when it names none (Explore then
     * opens on the viewer's own interests). Ids that no longer exist are
     * dropped, so an old link still opens instead of failing the listing APIs.
     *
     * @return list<int>|null
     */
    public function interestSelection(): ?array
    {
        /** @var list<int>|null $ids */
        $ids = $this->validated('interest_ids');
        if ($ids === null || $ids === []) {
            return $ids;
        }

        $known = Interest::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return array_values(array_filter($ids, fn (int $id): bool => in_array($id, $known, true)));
    }

    /**
     * @param  list<string>  $allowed
     */
    private static function known(mixed $value, array $allowed): ?string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }

    /**
     * `3,7,x,7` becomes [3, 7]: positive integers only, first occurrence kept.
     * Also reads the Explore view a media page's `from` names
     * ({@see ExploreMediaListing::context()}).
     *
     * @return list<int>
     */
    public static function parseInterestIds(string $raw): array
    {
        $ids = [];
        foreach (explode(',', $raw) as $token) {
            $token = trim($token);
            // At most 15 digits, as the client accepts: well inside both PHP's
            // and JavaScript's safe integer range.
            $id = preg_match('/^\d{1,15}$/', $token) === 1 ? (int) $token : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
            if (count($ids) === self::MAX_INTERESTS) {
                break;
            }
        }

        return array_values($ids);
    }
}
