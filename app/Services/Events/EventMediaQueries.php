<?php

namespace App\Services\Events;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\User;
use App\Services\Moderation\RestrictionGate;
use Illuminate\Database\Eloquent\Builder;

/** The Event media a viewer can open, and the Event review queue. */
class EventMediaQueries
{
    public function __construct(private readonly RestrictionGate $restrictions) {}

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
     * The review queue lists only finished uploads awaiting review.
     *
     * @return Builder<Media>
     */
    public function awaitingReview(User $viewer): Builder
    {
        return $this->visibleTo($viewer)->where('upload_status', 'ready')->whereNotNull('media.submitted_at')->pendingReview();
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
