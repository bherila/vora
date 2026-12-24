<?php

namespace App\Services\Events;

use App\Models\Event;
use App\Models\EventMediaPin;
use App\Models\Media;
use App\Models\User;
use App\Support\HideGraph;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The items organizers keep at the top of an Event. A pin names one upload,
 * never its version group, and grants nobody access to it.
 *
 * Deleting the upload or moving it to another Event ends the pin. While the
 * upload is only hidden (under review, or its uploader is disabled) the pin
 * waits, but it holds no place: the next pin that needs its slot replaces it.
 */
final class EventPins
{
    public const MAX_PINS = 6;

    public function __construct(private readonly EventPhotoVersions $versions) {}

    /** @return Collection<int, Media> The pinned items this viewer may see, in pin order. */
    public function visibleTo(User $viewer, Event $event): Collection
    {
        $order = $this->pins($event)->pluck('media_id')->flip();
        if ($order->isEmpty()) {
            return new Collection;
        }

        return $this->shownTo($viewer, $event)->whereKey($order->keys())
            ->with(['event.members:id', 'user', 'interests', 'tags'])->get()
            ->sortBy(fn (Media $media): int => $order[$media->id])->values();
    }

    /** @param list<string> $ulids */
    public function change(User $actor, Event $event, string $action, array $ulids): void
    {
        DB::transaction(function () use ($actor, $event, $action, $ulids): void {
            // The account before the Event, as uploads and Event edits lock
            // them. The Event lock serializes organizers changing its pins.
            User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            match ($action) {
                'pin' => $this->pin($actor, $event, $ulids),
                'unpin' => $this->unpin($event, $ulids),
                'reorder' => $this->reorder($actor, $event, $ulids),
            };
        });
    }

    /** @param list<string> $ulids */
    private function pin(User $actor, Event $event, array $ulids): void
    {
        // Locked, so an upload being deleted or moved cannot be pinned meanwhile.
        $media = $this->versions->publishedMedia($actor)->where('media.event_id', $event->id)->whereIn('media.ulid', $ulids)
            ->orderBy('media.id')->lockForUpdate()->get(['media.id', 'media.ulid']);
        abort_if($media->count() !== count($ulids), 422, __('Only published photos and videos in this event can be pinned.'));

        $pins = $this->pins($event)->get();
        $added = array_values(array_diff($this->inOrder($media, $ulids), $pins->pluck('media_id')->all()));
        if ($added === []) {
            return;
        }
        // Counted for everyone, not for this organizer: a pin only they cannot
        // see still shows to attendees, so it keeps its place.
        $showing = $this->versions->published()->where('media.event_id', $event->id)
            ->whereKey($pins->pluck('media_id'))->pluck('media.id');
        abort_if($showing->count() + count($added) > self::MAX_PINS, 422, __('An event can have :max pins. Unpin one first.', ['max' => self::MAX_PINS]));
        $excess = $pins->count() + count($added) - self::MAX_PINS;
        if ($excess > 0) {
            EventMediaPin::query()->whereKey($pins->whereNotIn('media_id', $showing)->take(-$excess)->modelKeys())->delete();
        }

        $position = (int) $pins->max('position');
        foreach ($added as $id) {
            EventMediaPin::create(['event_id' => $event->id, 'media_id' => $id, 'position' => ++$position, 'pinned_by' => $actor->id]);
        }
    }

    /** @param list<string> $ulids */
    private function unpin(Event $event, array $ulids): void
    {
        $this->pins($event)->whereIn('media_id', Media::withTrashed()->whereIn('ulid', $ulids)->pluck('id'))->delete();
    }

    /** @param list<string> $ulids */
    private function reorder(User $actor, Event $event, array $ulids): void
    {
        $pins = $this->pins($event)->get();
        $visible = $this->shownTo($actor, $event)
            ->whereKey($pins->pluck('media_id'))->get(['media.id', 'media.ulid']);
        $order = $this->inOrder($visible, $ulids);
        abort_if(count($order) !== count($ulids) || $visible->count() !== count($ulids), 409,
            __('The pins changed. Check for updates and try again.'));

        // Share out the places the listed pins held; pins this organizer
        // cannot see keep theirs.
        $positions = $pins->whereIn('media_id', $order)->pluck('position')->sort()->values();
        $pins = $pins->keyBy('media_id');
        foreach ($order as $index => $id) {
            $pins[$id]->update(['position' => $positions[$index]]);
        }
    }

    /**
     * What the Pinned section can show this person. Like the gallery, it
     * leaves out what they hid from their own view ({@see HideGraph}).
     *
     * @return Builder<Media>
     */
    private function shownTo(User $viewer, Event $event): Builder
    {
        return HideGraph::excludeHidden($this->versions->publishedMedia($viewer)->where('media.event_id', $event->id), $viewer->id);
    }

    /** @return Builder<EventMediaPin> */
    private function pins(Event $event): Builder
    {
        return EventMediaPin::query()->where('event_id', $event->id)->orderBy('position')->orderBy('id');
    }

    /**
     * The ids of the listed items, in the order of $ulids; unknown ones drop out.
     *
     * @param  Collection<int, Media>  $media
     * @param  list<string>  $ulids
     * @return list<int>
     */
    private function inOrder(Collection $media, array $ulids): array
    {
        $ids = $media->pluck('id', 'ulid');

        return array_values(array_filter(array_map(fn (string $ulid): ?int => $ids->get($ulid), $ulids)));
    }
}
