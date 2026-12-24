<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\TagEventMediaRequest;
use App\Mcp\ProposeMediaTag;
use App\Models\Media;
use App\Models\MediaTag;
use App\Services\Events\EventEditReview;
use App\Services\Events\EventGallery;
use App\Services\Events\EventMediaQueries;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class EventTagController extends Controller
{
    private const MAX_MATCHES = 10000;

    /** The browser previews and confirms exactly the same set, including unloaded pages. */
    public function __invoke(TagEventMediaRequest $request, EventGallery $gallery, EventMediaQueries $queries): JsonResponse
    {
        $actor = $request->user();
        $params = $request->safe()->except(['confirmation']);
        $token = $request->validated('confirmation');
        if (isset($params['proposal'])) {
            ProposeMediaTag::verify($actor, $params);
        }

        return DB::transaction(function () use ($actor, $request, $gallery, $queries, $params, $token): JsonResponse {
            $tag = MediaTag::query()->where('slug', $params['label'])->lockForUpdate()->firstOrFail();
            $selected = $params['scope'] === 'selected';
            $query = $selected
                ? $queries->visibleTo($actor)->whereIn('media.ulid', $params['files'])
                : $gallery->matching($request, allVersions: true);
            $rows = $query->setEagerLoads([])->where('media.upload_status', 'ready')
                ->orderBy('media.id')->limit(self::MAX_MATCHES + 1)->lockForUpdate()
                ->get(['media.id', 'media.ulid', 'media.event_id', 'media.user_id', 'media.moderation_status']);
            abort_if($selected && $rows->count() !== count($params['files']), 409, __('Your selection changed. Refresh and select again.'));
            abort_if($rows->count() > self::MAX_MATCHES, 422, __('Narrow your filters to 10,000 uploads or fewer.'));

            $ids = $rows->modelKeys();
            $assigned = DB::table('media_tag_assignments')->where('media_tag_id', $tag->id)
                ->whereIntegerInRaw('media_id', $ids)->orderBy('media_id')->pluck('media_id')->all();
            $add = $params['action'] === 'add';
            $changes = $add ? array_values(array_diff($ids, $assigned)) : $assigned;
            ksort($params);
            $snapshot = [$params, $tag->id, $tag->name, $rows->map(fn (Media $m) => $m->getAttributes())->all(), $assigned];
            $result = ['matched' => count($ids), 'changed' => count($changes), 'label' => $tag->name,
                'events' => $rows->pluck('event_id')->unique()->count(), 'uploaders' => $rows->pluck('user_id')->unique()->count()];
            if ($preview = EventEditReview::check($actor, 'tags', $token, $snapshot, $result)) {
                return $preview;
            }
            foreach (array_chunk($changes, 400) as $chunk) {
                $pivot = DB::table('media_tag_assignments');
                if ($add) {
                    $pivot->insert(array_map(fn (int $id): array => ['media_tag_id' => $tag->id, 'media_id' => $id], $chunk));
                } else {
                    $pivot->where('media_tag_id', $tag->id)->whereIntegerInRaw('media_id', $chunk)->delete();
                }
            }

            return response()->json(['data' => $result]);
        });
    }
}
