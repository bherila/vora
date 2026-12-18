<?php

namespace App\Http\Controllers\Admin;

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

    /** @return array<string, int> */
    public function counts(User $viewer): array
    {
        $counts = [
            'reports' => Report::open()->count(),
            'users' => User::query()->pendingApproval()->count(),
            'media' => Media::query()->inReviewQueue()->whereIn('moderation_status', ['pending', 'requested'])->count(),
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
