<?php

namespace App\Http\Requests\Media;

use App\Enums\Audience;
use App\Enums\ModerationStatus;
use App\Models\Media;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The owner's own media listing ("Profile media" in the Library). On top of the
 * shared discovery filters it narrows by who can see an item, which identity
 * posted it, review state, and title, and picks a sort. These filters describe
 * the owner's own rows only; the caller scopes the query to them.
 */
class ListOwnMediaRequest extends ListMediaRequest
{
    /** "Only me" is an empty Specific-people allowlist, split out so it reads as its own choice. */
    public const AUDIENCE_FILTERS = ['only_me', 'specific', 'mutuals', 'followers', 'everyone'];

    /**
     * Narrower "who can see it" choices the Privacy check offers on top of the
     * audiences: Everyone split by whether Explore lists it, and items anyone
     * can open through an active public link, whatever their audience.
     */
    public const SHARING_FILTERS = ['explore', 'unlisted', 'public_link'];

    public const SORTS = ['newest', 'oldest', 'title'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'audience' => ['nullable', Rule::in([...self::AUDIENCE_FILTERS, ...self::SHARING_FILTERS])],
            // Adds meta.sharing_counts (the Privacy check's summary).
            'sharing_counts' => ['nullable', 'boolean'],
            // "account" for the person's own profile, or one of their persona ids.
            'posted_as' => ['nullable', 'string', 'regex:/^(account|[1-9][0-9]{0,9})$/'],
            'review' => ['nullable', Rule::in(['in_review', 'live'])],
            // Uploads reserved in private mode that the owner has not submitted.
            'submitted' => ['nullable', Rule::in(['submitted', 'not_submitted'])],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'q' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $postedAs = $this->input('posted_as');
            if (! is_string($postedAs) || $postedAs === 'account' || $validator->errors()->has('posted_as')) {
                return;
            }
            if (! $this->user()?->characters()->whereKey((int) $postedAs)->exists()) {
                $validator->errors()->add('posted_as', __('Choose one of your own personas.'));
            }
        }];
    }

    /**
     * Apply every owner filter except "who can see it", so the audience counts
     * can share them.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function applyScopeFilters(Builder $query): Builder
    {
        $postedAs = $this->validated('posted_as');
        if ($postedAs === 'account') {
            $query->whereNull('character_id');
        } elseif (is_string($postedAs)) {
            $query->where('character_id', (int) $postedAs);
        }

        $review = $this->validated('review');
        if ($review === 'in_review') {
            $query->whereNotNull('submitted_at')->where('moderation_status', '!=', ModerationStatus::Approved->value);
        } elseif ($review === 'live') {
            $query->where('moderation_status', ModerationStatus::Approved->value);
        }

        $submitted = $this->validated('submitted');
        if ($submitted === 'not_submitted') {
            $query->whereNull('submitted_at');
        } elseif ($submitted === 'submitted') {
            $query->whereNotNull('submitted_at');
        }

        $search = $this->validated('q');
        if (is_string($search) && $search !== '') {
            $query->where('title', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function applyAudienceFilter(Builder $query): Builder
    {
        return match ($this->validated('audience')) {
            'only_me' => $query->where('audience', Audience::SpecificPeople->value)->doesntHave('audienceMembers'),
            'specific' => $query->where('audience', Audience::SpecificPeople->value)->has('audienceMembers'),
            'mutuals' => $query->where('audience', Audience::Mutuals->value),
            'followers' => $query->where('audience', Audience::Followers->value),
            'everyone' => $query->where('audience', Audience::Everyone->value),
            'explore' => $query->where('audience', Audience::Everyone->value)->where('discoverable', true),
            'unlisted' => $query->where('audience', Audience::Everyone->value)->where('discoverable', false),
            'public_link' => $query->whereHas('shareLinks', fn (Builder $links) => $links->active()),
            default => $query,
        };
    }

    public function wantsSharingCounts(): bool
    {
        return $this->boolean('sharing_counts');
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function applySort(Builder $query): Builder
    {
        return match ($this->validated('sort')) {
            'oldest' => $query->oldest()->oldest('id'),
            // Untitled items sort last; ties keep upload order.
            'title' => $query->orderByRaw('title IS NULL')->orderBy('title')->latest('id'),
            default => $query->latest()->latest('id'),
        };
    }
}
