<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ModerationStatus;
use App\Enums\ReportStatus;
use App\Enums\SiteFeature;
use App\Http\Controllers\Controller;
use App\Services\Admin\ModerationQueues;
use App\Support\SiteFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * How much work waits in each admin queue, read-only. Every count comes from
 * the query its queue page lists ({@see ModerationQueues}), and a queue whose
 * feature is off is named as hidden instead of counted, as the Admin menu
 * leaves out its link.
 */
class AdminWorkSummaryController extends Controller
{
    /**
     * SiteFeatures is scoped, so it is resolved per call, never held by the
     * controller (the router keeps controller instances in long-lived workers).
     */
    public function __invoke(Request $request, ModerationQueues $queues, SiteFeatures $features): JsonResponse
    {
        $eventsOn = $features->enabled(SiteFeature::Events);
        $definitions = [
            [
                'key' => 'accounts', 'feature' => null, 'name' => 'Account approval',
                'label' => 'Accounts waiting for approval', 'one' => 'account waiting for approval', 'many' => 'accounts waiting for approval',
                'detail' => 'Users › Needs approval',
                'url' => route('admin.users', ['status' => 'pending'], false),
                'query' => fn (): Builder => $queues->accounts('pending'),
            ],
            [
                'key' => 'media', 'feature' => null, 'name' => 'Media review',
                'label' => 'Uploads waiting for review', 'one' => 'upload waiting for review', 'many' => 'uploads waiting for review',
                'detail' => $eventsOn
                    ? 'Every upload, Event uploads included. Unfinished uploads aren’t counted.'
                    : 'Profile and gallery uploads. Unfinished uploads aren’t counted.',
                'url' => route('admin.media', [], false),
                'query' => fn (): Builder => $queues->media(ModerationStatus::Pending),
            ],
            [
                'key' => 'event_media', 'feature' => SiteFeature::Events, 'name' => 'Event upload review',
                'label' => 'Event uploads waiting for review', 'one' => 'Event upload waiting for review', 'many' => 'Event uploads waiting for review',
                'detail' => 'Event photos and videos, also counted in uploads.',
                'url' => route('events.index', ['review' => 1], false),
                'query' => fn (): Builder => $queues->eventMedia($request->user()),
                'part_of' => 'media',
            ],
            [
                'key' => 'reports', 'feature' => null, 'name' => 'Abuse reports',
                'label' => 'Open reports', 'one' => 'open report', 'many' => 'open reports',
                'detail' => 'Reports › Open',
                'url' => route('admin.reports', [], false),
                'query' => fn (): Builder => $queues->reports(ReportStatus::Open),
            ],
            [
                'key' => 'stories', 'feature' => SiteFeature::Stories, 'name' => 'Story review',
                'label' => 'Stories waiting for review', 'one' => 'story waiting for review', 'many' => 'stories waiting for review',
                'detail' => 'Story review › Pending',
                'url' => route('admin.stories', [], false),
                'query' => fn (): Builder => $queues->stories(ModerationStatus::Pending),
            ],
            [
                'key' => 'posts', 'feature' => SiteFeature::Feed, 'name' => 'Posts review',
                'label' => 'Posts waiting for review', 'one' => 'post waiting for review', 'many' => 'posts waiting for review',
                'detail' => 'Posts review › Pending',
                'url' => route('admin.posts', [], false),
                'query' => fn (): Builder => $queues->posts(ModerationStatus::Pending),
            ],
        ];

        $shown = [];
        $hidden = [];
        foreach ($definitions as $queue) {
            $feature = $queue['feature'];
            if ($feature instanceof SiteFeature && ! $features->enabled($feature)) {
                $hidden[] = [
                    'key' => $queue['key'],
                    'name' => $queue['name'],
                    'feature' => $feature->value,
                    'feature_label' => $feature->label(),
                    'message' => "{$queue['name']} isn’t shown because {$feature->label()} is off.",
                ];

                continue;
            }
            $count = $queue['query']()->count();
            $shown[] = [
                'key' => $queue['key'],
                'label' => $queue['label'],
                'sentence' => $count.' '.($count === 1 ? $queue['one'] : $queue['many']),
                'detail' => $queue['detail'],
                'count' => $count,
                'url' => $queue['url'],
                // Rows also counted in another queue's total.
                'part_of' => $queue['part_of'] ?? null,
            ];
        }

        return response()->json(['success' => true, 'data' => ['queues' => $shown, 'hidden' => $hidden]]);
    }
}
