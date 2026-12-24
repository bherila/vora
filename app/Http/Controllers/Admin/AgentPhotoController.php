<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\ApplyAgentPhotosRequest;
use App\Mcp\Code\PhotoReview;
use App\Services\Media\AdminMediaResponseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class AgentPhotoController
{
    public function show(Request $request, string $id, PhotoReview $reviews, AdminMediaResponseService $previews): Response
    {
        $actor = $request->user();
        $plan = $reviews->plan($actor, $id);
        $items = $reviews->rows($actor, $plan, array_keys($plan['files']));
        $images = [];
        if ($plan['action'] === 'approve') {
            foreach ($items as $item) {
                $extras = $previews->extras($item);
                abort_unless($extras['url'] && (! $item->playbackThumbnailKey() || $extras['thumbnail_url'])
                    && (! $item->playbackDisplayKey() || $extras['display_url']), 409);
                $images[$item->id] = array_filter([__('Original') => $extras['url'], __('Thumbnail') => $extras['thumbnail_url'], __('Display') => $extras['display_url']]);
            }
        }
        $confirmation = Str::random(64);
        Cache::put($this->confirmationKey($request, $id), hash('sha256', $confirmation), $plan['expires'] - now()->timestamp);
        $action = $plan['action'];
        $title = match ($action) {
            'approve' => __('Approve pending photos'),
            'add' => __('Add tag :name', ['name' => $plan['name']]),
            'remove' => __('Remove tag :name', ['name' => $plan['name']]),
            'group' => __('Group ungrouped photo versions'),
            'consolidate' => __('Consolidate original uploads'),
        };
        $items->first()->newCollection($items->all())->load('event:id,name');
        $steps = $plan['tag'] ? 1 : $items->count();

        return response()->view('media.agent-photos', compact('id', 'action', 'title', 'items', 'images', 'confirmation', 'steps'), 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY',
        ]);
    }

    private function confirmationKey(Request $request, string $id): string
    {
        return 'photo-confirm:'.$id.':'.hash('sha256', $request->session()->token());
    }

    public function apply(ApplyAgentPhotosRequest $request, string $id, PhotoReview $reviews): JsonResponse
    {
        $data = $request->validated();
        $actor = $request->user();
        $plan = $reviews->plan($actor, $id);
        abort_unless(hash_equals((string) Cache::get($this->confirmationKey($request, $id)), hash('sha256', $data['confirmation'])), 409);

        return response()->json(['changed' => $reviews->apply($actor, $plan, (int) $data['step'])]);
    }
}
