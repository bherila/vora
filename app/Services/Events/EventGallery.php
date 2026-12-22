<?php

namespace App\Services\Events;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Http\Requests\Events\EventMediaRequest;
use App\Models\Event;
use App\Models\Media;
use App\Models\MediaTag;
use App\Support\HideGraph;
use App\Support\VideoQuality;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** One visibility and filtering path for the gallery and organizer selections. */
final class EventGallery
{
    public function __construct(
        private readonly EventMediaQueries $queries,
        private readonly EventSettings $settings,
        private readonly EventPhotoVersions $photoVersions,
        private readonly EventAttendeeDirectory $directory,
    ) {}

    /** @param Builder<Media> $query */
    private function searchGallery(Builder $query, EventMediaRequest $request): void
    {
        if ($request->filled('title')) {
            // Literal substring, even for titles containing % or _.
            $lower = $query->getConnection()->getDriverName() === 'sqlite' ? 'vora_unicode_lower' : 'LOWER';
            $query->whereRaw("INSTR({$lower}(media.title), ?) > 0", [mb_strtolower($request->validated('title'), 'UTF-8')]);
        }
        $from = $request->validated('from');
        $to = $request->validated('to');
        if ($from === null && $to === null) {
            return;
        }

        $timezone = Event::where('ulid', $request->validated('event_ulid'))->value('timezone');
        if ($timezone === null) {
            return; // The existing Event predicate already excludes missing Events.
        }
        if ($from !== null) {
            $query->where('media.gallery_sort_at', '>=', CarbonImmutable::parse($from, $timezone)->utc());
        }
        if ($to !== null) {
            // The next local midnight, even for a 23- or 25-hour calendar day.
            $nextDate = CarbonImmutable::parse($to, 'UTC')->addDay()->toDateString();
            $query->where('media.gallery_sort_at', '<', CarbonImmutable::parse($nextDate, $timezone)->utc());
        }
    }

    /** @return Builder<Media> */
    private function scope(EventMediaRequest $request): Builder
    {
        $viewer = $request->user();
        $query = $request->boolean('review')
            ? $this->queries->awaitingReview($viewer)
            : $this->queries->visibleTo($viewer)->where(fn (Builder $published) => $published->where('user_id', $viewer->id)->orWhere('moderation_status', '!=', ModerationStatus::Pending->value));
        if (! $request->boolean('review')) {
            // The review queue shows every waiting upload, whatever the reviewer hid for themself.
            HideGraph::excludeHidden($query, $viewer->id);
        }
        if ($ulid = $request->validated('event_ulid')) {
            $query->whereHas('event', fn (Builder $event) => $event->where('ulid', $ulid));
        }

        return $query;
    }

    /** Only advertise tags used on media the viewer may see, even across Events.
     * @return Collection<int, MediaTag>
     */
    public function tags(EventMediaRequest $request): Collection
    {
        $visible = $this->scope($request)->select('media.id');

        return MediaTag::query()->whereIn('id', fn ($tags) => $tags->from('media_tag_assignments')
            ->select('media_tag_id')->whereIn('media_id', $visible))->orderBy('name')->get();
    }

    /** @return Builder<Media> */
    public function matching(EventMediaRequest $request, bool $allVersions = false): Builder
    {
        $viewer = $request->user();
        $query = $this->scope($request);
        // Filter the candidate uploads before ranking copies from different owners.
        if ($source = $request->validated('source')) {
            $query->whereHas('tags', fn (Builder $tags) => $tags->where('slug', MediaTag::OFFICIAL), $source === 'official' ? '>=' : '<', 1);
        }
        if (($tag = $request->validated('tag')) !== null) {
            $query->whereHas('tags', fn (Builder $tags) => $tags->where('slug', $tag));
        }
        if ($filter = $request->validated('video')) {
            VideoQuality::filter($query->where('media.type', MediaType::Video->value), (string) $filter);
        }
        // An attendee this account cannot discover filters to nothing, as a
        // missing one does, so the filter cannot reveal who else exists.
        if ($id = $request->validated('attendee_id')) {
            $query->where('user_id', $this->directory->canDiscover($viewer, (int) $id) ? (int) $id : 0);
        }
        $curators = null;
        if ($request->boolean('featured')) {
            $curators = $this->settings->featuredCurators($viewer)->pluck('id')->all();
        }
        if ($id = $request->validated('favorites_of')) {
            $curators = $this->directory->canDiscover($viewer, (int) $id) ? [(int) $id] : [];
        }
        if ($curators !== null) {
            $query->whereExists(fn ($favorites) => $favorites->selectRaw('1')->from('favorites')
                ->whereColumn('favorites.favoritable_id', 'media.id')->where('favorites.favoritable_type', (new Media)->getMorphClass())
                ->whereIn('favorites.user_id', $curators));
        }
        if (! $allVersions) {
            $query = $this->photoVersions->collapse($query);
        }
        // Search the cards the viewer would see: a matching superseded
        // version must never promote itself into the gallery.
        $this->searchGallery($query, $request);

        return $query;
    }
}
