<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Models\Post;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\Events\EventMediaQueries;
use App\Support\InstanceFeatures;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

class AdminWorkQueueController
{
    public function __construct(private readonly EventMediaQueries $events) {}

    public function __invoke(Request $request): Response
    {
        try {
            $queueCounts = $this->counts($request->user());
        } catch (Throwable $failure) {
            report($failure);
            $queueCounts = null;
        }

        return response()->view('admin.work-queue', compact('queueCounts'), $queueCounts === null ? 503 : 200)
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Each count is exactly what its row's link lists (see the view's links).
     *
     * @return array<string, int>
     */
    public function counts(User $viewer): array
    {
        $counts = [
            'reports' => Report::open()->count(),
            'users' => User::query()->pendingApproval()->count(),
            // Two rows, as the media page lists them: new uploads are approved
            // or rejected, while a review request on media an admin hid is
            // answered with Restore or Keep hidden.
            'media' => Media::query()->inReviewQueue()->pendingReview()->count(),
            'media_requested' => Media::query()->inReviewQueue()->moderationStatus(ModerationStatus::Requested)->count(),
        ];
        if (InstanceFeatures::enabled('events')) {
            $counts['events'] = $this->events->awaitingReview($viewer)->count();
        }
        if (InstanceFeatures::enabled('stories')) {
            $counts['stories'] = Story::query()->pendingReview()->count();
        }
        if (InstanceFeatures::enabled('feed')) {
            $counts['posts'] = Post::query()->pendingReview()->count();
        }

        return $counts;
    }
}
