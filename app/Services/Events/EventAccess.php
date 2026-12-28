<?php

namespace App\Services\Events;

use App\Enums\EventOriginalDownloads;
use App\Enums\EventVisibility;
use App\Enums\MediaPurpose;
use App\Enums\OriginalDownloadOverride;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Support\InstanceFeatures;
use Illuminate\Database\Eloquent\Builder;

class EventAccess
{
    public function enabled(): bool
    {
        return InstanceFeatures::enabled('events');
    }

    /**
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    public function visibleTo(Builder $query, ?User $viewer): Builder
    {
        if (! $this->enabled() || ! $this->isCurrent($viewer)) {
            return $query->whereRaw('1 = 0');
        }
        if ($viewer->isAdmin()) {
            return $query;
        }

        return $query->where(fn (Builder $visible) => $visible->where('visibility', EventVisibility::Everyone->value)
            ->orWhereHas('members', fn (Builder $members) => $members->where('users.id', $viewer->id)));
    }

    public function canView(?User $viewer, ?Event $event): bool
    {
        if (! $event instanceof Event || ! $this->enabled() || ! $this->isCurrent($viewer)) {
            return false;
        }
        if ($viewer->isAdmin() || $event->visibility === EventVisibility::Everyone) {
            return true;
        }

        return $event->relationLoaded('members') ? $event->members->contains('id', $viewer->id)
            : $event->members()->where('users.id', $viewer->id)->exists();
    }

    /**
     * Whether $viewer runs $event: a site administrator, or a host an
     * administrator chose. Hosts look after the guest list, review uploads and
     * pin media in their own Event, and nothing else: editing the Event itself
     * and every other admin surface stay with administrators.
     */
    public function canManage(?User $viewer, ?Event $event): bool
    {
        if (! $event instanceof Event || ! $this->enabled() || ! $this->isCurrent($viewer)) {
            return false;
        }
        if ($viewer->isAdmin()) {
            return true;
        }
        if ($event->relationLoaded('hosts')) {
            return $event->hosts->contains('id', $viewer->id);
        }

        return $event->relationLoaded('members')
            ? $event->members->contains(fn (User $member): bool => $member->id === $viewer->id && (bool) $member->getRelationValue('pivot')?->getAttribute('is_host'))
            : $event->hosts()->where('users.id', $viewer->id)->exists();
    }

    /**
     * The Events $viewer runs, by the same rule as canManage().
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    public function managedBy(Builder $query, ?User $viewer): Builder
    {
        if (! $this->enabled() || ! $this->isCurrent($viewer)) {
            return $query->whereRaw('1 = 0');
        }

        return $viewer->isAdmin() ? $query
            : $query->whereHas('hosts', fn (Builder $hosts) => $hosts->where('users.id', $viewer->id));
    }

    /** Whether $viewer runs any Event, and so has a review queue. */
    public function managesAny(?User $viewer): bool
    {
        return $viewer?->isAdmin() || $this->managedBy(Event::query(), $viewer)->exists();
    }

    /** @phpstan-assert-if-true User $viewer */
    private function isCurrent(?User $viewer): bool
    {
        return $viewer instanceof User && ! $viewer->trashed() && $viewer->isActive() && $viewer->isApproved();
    }

    /**
     * Whether $viewer may download $media's original file (single download,
     * ZIP, or a saved Library copy). Callers check that the viewer can see the
     * item first; this only answers the download question. The uploader and
     * the organizers (admins and the Event's hosts) always may; anyone else follows the uploader's
     * per-item choice, then the Event's default. Every route that serves an
     * original requires a signed-in session, so a guest never gets here.
     */
    public function canDownloadOriginal(User $viewer, Media $media): bool
    {
        if ($media->purpose !== MediaPurpose::Event || $media->user_id === $viewer->id || $viewer->isAdmin()) {
            return true;
        }

        $allowed = match ($media->original_download ?? OriginalDownloadOverride::Inherit) {
            OriginalDownloadOverride::Allow => true,
            OriginalDownloadOverride::Block => false,
            OriginalDownloadOverride::Inherit => $this->eventDefault($media->event) === EventOriginalDownloads::Everyone,
        };

        return $allowed || $this->canManage($viewer, $media->event);
    }

    public function eventDefault(?Event $event): EventOriginalDownloads
    {
        return $event?->original_downloads ?? EventOriginalDownloads::Everyone;
    }
}
