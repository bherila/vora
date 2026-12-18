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
use Illuminate\Database\Query\Builder as QueryBuilder;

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

    /**
     * Limit $query to Events the account in $userColumn (a column of an outer
     * users query) may view: the rule {@see canView()} applies, written as SQL.
     * The caller limits that account to an approved, active one. Keep the two
     * in step.
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    public function viewableByUserColumn(Builder $query, string $userColumn): Builder
    {
        return $query->where(fn (Builder $event) => $event->where('events.visibility', EventVisibility::Everyone->value)
            ->orWhereExists(fn (QueryBuilder $members) => $members->from('event_user')
                ->whereColumn('event_user.event_id', 'events.id')->whereColumn('event_user.user_id', $userColumn))
            // User::isAdmin(): user id 1, or the admin flag.
            ->orWhereExists(fn (QueryBuilder $admins) => $admins->from('users as event_admins')
                ->whereColumn('event_admins.id', $userColumn)
                ->where(fn (QueryBuilder $admin) => $admin->where('event_admins.id', 1)->orWhere('event_admins.is_admin', true))));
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
