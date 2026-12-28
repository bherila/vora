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
        if (! $this->enabled() || ! $viewer instanceof User || $viewer->trashed() || ! $viewer->isActive() || ! $viewer->isApproved()) {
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
        if (! $event instanceof Event || ! $this->enabled() || ! $viewer instanceof User
            || $viewer->trashed() || ! $viewer->isActive() || ! $viewer->isApproved()) {
            return false;
        }
        if ($viewer->isAdmin() || $event->visibility === EventVisibility::Everyone) {
            return true;
        }

        return $event->relationLoaded('members') ? $event->members->contains('id', $viewer->id)
            : $event->members()->where('users.id', $viewer->id)->exists();
    }

    /** Whether $viewer may manage this Event's guests and its guest link. */
    public function canManage(User $viewer, ?Event $event): bool
    {
        return $viewer->isAdmin() && $this->canView($viewer, $event);
    }

    /**
     * Whether $viewer may download $media's original file (single download,
     * ZIP, or a saved Library copy). Callers check that the viewer can see the
     * item first; this only answers the download question. The uploader and
     * admins (the organizers) always may; anyone else follows the uploader's
     * per-item choice, then the Event's default. Every route that serves an
     * original requires a signed-in session, so a guest never gets here.
     */
    public function canDownloadOriginal(User $viewer, Media $media): bool
    {
        if ($media->purpose !== MediaPurpose::Event || $media->user_id === $viewer->id || $viewer->isAdmin()) {
            return true;
        }

        return match ($media->original_download ?? OriginalDownloadOverride::Inherit) {
            OriginalDownloadOverride::Allow => true,
            OriginalDownloadOverride::Block => false,
            OriginalDownloadOverride::Inherit => $this->eventDefault($media->event) === EventOriginalDownloads::Everyone,
        };
    }

    public function eventDefault(?Event $event): EventOriginalDownloads
    {
        return $event?->original_downloads ?? EventOriginalDownloads::Everyone;
    }
}
