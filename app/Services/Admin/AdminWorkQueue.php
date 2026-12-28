<?php

namespace App\Services\Admin;

use App\Enums\ModerationStatus;
use App\Models\InterestRequest;
use App\Models\Media;
use App\Models\Post;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\Events\EventMediaQueries;
use App\Services\Media\PhotoCopies;
use App\Services\Media\VideoQueue;
use App\Support\InstanceFeatures;
use Throwable;

/**
 * What waits for an administrator's decision, for the admin landing page and
 * the total in the Admin menu. The layout reads it on every page an admin
 * opens, so each queue is one count query.
 */
class AdminWorkQueue
{
    public function __construct(private readonly EventMediaQueries $events, private readonly AttendeeAccess $access, private readonly VideoQueue $videos, private readonly PhotoCopies $photos) {}

    /**
     * Each count is exactly what its row's link lists (see the links in
     * admin/work-queue.blade.php). Nothing is listed in two queues, so the sum
     * of the counts is the number of items waiting.
     *
     * @return array<string, int>
     */
    public function counts(User $viewer): array
    {
        $eventsOn = InstanceFeatures::enabled('events');
        $media = Media::query()->inReviewQueue()->pendingReview();
        if ($eventsOn) {
            // Counted under Event uploads instead. With Events off there is no
            // such queue, so Media keeps them.
            $this->events->exceptAwaitingReview($media, $viewer);
        }
        $counts = [
            'reports' => Report::open()->count(),
            'users' => User::query()->pendingApproval()->count(),
            'appeals' => $this->access->appealing(User::query())->count(),
            // Two rows, as the media page lists them: new uploads are approved
            // or rejected, while a review request on media an admin hid is
            // answered with Restore or Keep hidden.
            'media' => $media->count(),
            'media_requested' => Media::query()->inReviewQueue()->moderationStatus(ModerationStatus::Requested)->count(),
        ];
        // Uploads that won't become viewable by themselves.
        $counts['processing'] = $this->videos->needsYou() + $this->photos->unviewable();
        if ($eventsOn) {
            $counts['events'] = $this->events->awaitingReview($viewer)->count();
        }
        if (InstanceFeatures::enabled('stories')) {
            $counts['stories'] = Story::query()->pendingReview()->count();
        }
        if (InstanceFeatures::enabled('feed')) {
            $counts['posts'] = Post::query()->pendingReview()->count();
        }
        if (InstanceFeatures::enabled('interests')) {
            $counts['interests'] = InterestRequest::query()->pending()->count();
        }

        return $counts;
    }

    /**
     * The counts, or null when they could not be read: the failure is
     * reported, and the page goes on without them.
     *
     * @return array<string, int>|null
     */
    public function countsOrNull(User $viewer): ?array
    {
        try {
            return $this->counts($viewer);
        } catch (Throwable $failure) {
            report($failure);

            return null;
        }
    }
}
