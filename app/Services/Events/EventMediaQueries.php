<?php

namespace App\Services\Events;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Moderation\RestrictionGate;
use App\Support\BlockGraph;
use Illuminate\Database\Eloquent\Builder;

/** The Event media a viewer can open, and the Event review queue. */
class EventMediaQueries
{
    public function __construct(
        private readonly RestrictionGate $restrictions,
        private readonly EventAccess $access,
    ) {}

    /** @return Builder<Media> */
    public function visibleTo(User $viewer): Builder
    {
        // Admins also reach finished uploads awaiting review, to moderate in place.
        $reviewer = $viewer->isAdmin();
        $query = Media::query()->where('purpose', MediaPurpose::Event->value)->viewableBy($viewer)
            ->where(function (Builder $ready) use ($viewer, $reviewer): void {
                $ready->where('user_id', $viewer->id)->orWhere(function (Builder $published): void {
                    $published->where('upload_status', 'ready')->where('moderation_status', 'approved')
                        ->whereHas('user', fn (Builder $owner) => $owner->active()->whereNotNull('approved_at'));
                });
                if ($reviewer) {
                    $ready->orWhere(fn (Builder $pending) => $pending->where('upload_status', 'ready')->where('moderation_status', ModerationStatus::Pending->value));
                }
            });
        if ($this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            $query->where('user_id', $viewer->id);
        }

        return $query->with(['event.members:id', 'user', 'interests']);
    }

    /**
     * One Event item this viewer can open: what visibleTo() lists, and for a
     * host an upload waiting in their own review queue. Lists never add the
     * queue to the gallery, so only a direct link needs this.
     */
    public function find(User $viewer, string $ulid): ?Media
    {
        return $this->visibleTo($viewer)->where('ulid', $ulid)->first()
            ?? ($viewer->isAdmin() ? null : $this->awaitingReview($viewer)->where('ulid', $ulid)->first());
    }

    /**
     * The review queue lists only finished uploads awaiting review: every
     * Event's for an admin, and for a host those of the Events they run.
     *
     * @return Builder<Media>
     */
    public function awaitingReview(User $viewer): Builder
    {
        $query = $viewer->isAdmin() ? $this->visibleTo($viewer) : $this->hosted($viewer);

        return $query->where('upload_status', 'ready')->whereNotNull('media.submitted_at')->pendingReview();
    }

    /**
     * Whether this viewer may review this upload now: play its review copy,
     * approve it or reject it.
     */
    public function canReview(User $viewer, Media $media): bool
    {
        return $media->isPendingEventUpload() && $this->awaitingReview($viewer)->whereKey($media->id)->exists();
    }

    /**
     * Media in the Events this account hosts, whatever its review state. As
     * with published media, an uploader whose account is unavailable or who is
     * blocked either way is left out; administrators still see theirs.
     *
     * @return Builder<Media>
     */
    private function hosted(User $host): Builder
    {
        $query = Media::query()->where('media.purpose', MediaPurpose::Event->value)
            ->whereIn('media.event_id', $this->access->managedBy(Event::query(), $host)->select('events.id'))
            ->whereHas('user', fn (Builder $owner) => $owner->active()->whereNotNull('approved_at'));
        BlockGraph::visibleTo($query, $host, 'media.user_id');
        if ($this->restrictions->denies($host, RestrictionCapability::MediaView)) {
            $query->where('media.user_id', $host->id);
        }

        return $query->with(['event.members:id', 'user', 'interests']);
    }

    /**
     * Leaves out exactly what the review queue above lists, so a media list
     * beside it neither repeats an upload nor loses one the queue omits.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function exceptAwaitingReview(Builder $query, User $viewer): Builder
    {
        return $query->whereNotIn('media.id', $this->awaitingReview($viewer)->select('media.id'));
    }
}
