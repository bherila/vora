<?php

namespace App\Services\Admin;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\ReportStatus;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\Events\EventMediaQueries;
use App\Services\Events\EventPhotoVersions;
use Illuminate\Database\Eloquent\Builder;

/**
 * What each admin queue holds. The queue pages list from these and the admin
 * work summary counts from them, so a count always matches its queue.
 */
class ModerationQueues
{
    public function __construct(
        private readonly EventMediaQueries $eventMedia,
        private readonly EventPhotoVersions $photoVersions,
    ) {}

    /**
     * Accounts for a Users filter. Deleted accounts appear only under "all"
     * and "deleted", so an admin can restore or purge them.
     *
     * @return Builder<User>
     */
    public function accounts(string $status): Builder
    {
        $query = User::withTrashed();
        if ($status === 'deleted') {
            return $query->whereNotNull('deleted_at');
        }
        if ($status !== 'all') {
            $query->whereNull('deleted_at');
        }

        return match ($status) {
            'pending' => $query->whereNull('approved_at'),
            'restricted' => $query->whereHas('restrictions', fn (Builder $restrictions) => $restrictions->active()),
            'banned' => $query->whereNotNull('banned_at'),
            // User::isAdmin() also recognizes the primary account without a flag.
            'admins' => $query->where(fn (Builder $users) => $users->where('id', 1)->orWhere('is_admin', true)),
            default => $query,
        };
    }

    /**
     * Media review: every finished upload, whatever its owner, privacy or
     * purpose. Rows still waiting for their upload are never listed, so they
     * can never be approved. A video, or a Live Photo's clip, awaiting review
     * enters the queue once its review copy exists, so its review version
     * never changes while a page shows it.
     *
     * @return Builder<Media>
     */
    public function media(?ModerationStatus $status = null): Builder
    {
        return Media::query()
            ->where('upload_status', 'ready')
            ->where(fn (Builder $reviewable) => $reviewable
                ->where('moderation_status', '!=', ModerationStatus::Pending->value)
                ->orWhere(fn (Builder $copied) => $copied
                    ->where(fn (Builder $video) => $video->where('type', '!=', MediaType::Video->value)->orWhereNotNull('reviewed_object_key'))
                    ->where(fn (Builder $clip) => $clip->whereNull('live_object_key')->orWhereNotNull('live_reviewed_object_key'))))
            ->when($status, fn (Builder $query, ModerationStatus $status) => $query->where('moderation_status', $status->value));
    }

    /**
     * The Event review queue (`/events?review=1`) as $admin sees it: finished
     * Event uploads awaiting review, one card per photo.
     *
     * @return Builder<Media>
     */
    public function eventMedia(User $admin): Builder
    {
        return $this->photoVersions->collapse($this->eventMedia->awaitingReview($admin));
    }

    /** @return Builder<Report> */
    public function reports(?ReportStatus $status = null): Builder
    {
        return Report::query()->when($status, fn (Builder $query, ReportStatus $status) => $query->where('status', $status->value));
    }

    /** @return Builder<Story> */
    public function stories(?ModerationStatus $status = null): Builder
    {
        return Story::query()->when($status, fn (Builder $query, ModerationStatus $status) => $query->where('moderation_status', $status->value));
    }

    /** @return Builder<Post> */
    public function posts(?ModerationStatus $status = null): Builder
    {
        return Post::query()->when($status, fn (Builder $query, ModerationStatus $status) => $query->where('moderation_status', $status->value));
    }

    /** @return Builder<PostComment> */
    public function postComments(?ModerationStatus $status = null): Builder
    {
        return PostComment::query()->when($status, fn (Builder $query, ModerationStatus $status) => $query->where('moderation_status', $status->value));
    }

    /** A moderation status from a query string; anything else means no filter. */
    public static function moderationStatus(mixed $value): ?ModerationStatus
    {
        return is_string($value) ? ModerationStatus::tryFrom($value) : null;
    }
}
