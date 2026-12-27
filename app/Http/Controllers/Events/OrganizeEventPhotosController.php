<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\OrganizeEventPhotosRequest;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventEditReview;
use App\Services\Events\EventPhotoEdits;
use App\Services\Events\EventPhotoVersions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OrganizeEventPhotosController extends Controller
{
    public function __invoke(OrganizeEventPhotosRequest $request, EventAccess $access, EventPhotoVersions $versions, EventPhotoEdits $edits): JsonResponse
    {
        $params = $request->safe()->except(['confirmation']);

        return DB::transaction(function () use ($request, $access, $versions, $edits, $params): JsonResponse {
            $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $action = $params['action'];
            $moving = $action === 'move';
            $events = Event::query()->whereIn('ulid', [$params['event'], $params['destination'] ?? null])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('ulid');
            $source = $events->get($params['event']);
            $destination = $events->get($params['destination'] ?? '');
            abort_unless($source && $access->canView($actor, $source), 404);
            if ($moving) {
                abort_unless($destination && $destination->id !== $source->id && $access->canView($actor, $destination), 404);
            }

            $query = $versions->visiblePhotos($actor)->where('media.event_id', $source->id);
            if (isset($params['folder'])) {
                // Only the uploader may query their folder paths. Match a literal directory boundary.
                $prefix = $params['folder'].'/';
                $query->where('media.user_id', $actor->id)->whereRaw('SUBSTR(HEX(media.source_path), 1, ?) = ?', [2 * strlen($prefix), strtoupper(bin2hex($prefix))]);
            } else {
                if (! $actor->isAdmin()) {
                    $query->where('media.user_id', $actor->id);
                }
                $query->whereIn('media.ulid', $params['files']);
            }
            $photos = $query->orderBy('media.id')->limit(1001)->lockForUpdate()->get();
            abort_if($photos->isEmpty() || (isset($params['files']) && $photos->count() !== count($params['files'])), 409,
                __('No matching photos or the selection changed. Select approved photos from one Event.'));
            $cards = null;
            if ($action === 'group') {
                [$photos, $cards] = $this->wholeGroups($actor, $versions, $source, $photos);
            }
            abort_if($photos->count() > 1000, 422, __('Choose up to 1,000 photos at a time.'));
            $cover = $photos->firstWhere('ulid', $params['cover'] ?? '');
            abort_if($action === 'group' && (! $cover || $photos->count() < 2), 422, __('Select at least two photos and choose one as the cover.'));
            if ($moving) {
                $edits->checkMove($actor, $photos, $destination);
            }

            $summary = ['count' => $photos->count(), 'uploaders' => $photos->pluck('user_id')->unique()->count(),
                'source' => $this->audience($source), 'destination' => $moving ? $this->audience($destination) : null,
                ...($cards === null ? [] : ['cards' => $cards])];
            $snapshot = [$params, $summary, $events->map(fn (Event $event) => [
                $event->getAttributes(), $event->members()->orderBy('users.id')->pluck('users.id')->all(),
            ])->all(), $photos->map(fn (Media $media) => $media->getAttributes())->all()];
            if ($preview = EventEditReview::check($actor, 'photos', $request->validated('confirmation'), $snapshot, $summary)) {
                return $preview;
            }
            match ($action) {
                'group' => $edits->group($photos->modelKeys(), $cover->id),
                'separate' => $edits->separate($photos),
                'move' => $edits->move($photos, $destination),
            };

            return response()->json(['data' => $summary]);
        });
    }

    /**
     * Merging takes every version of each selected card, so grouping a card with another
     * photo or card never leaves the card's other versions behind as a separate group.
     * Versions the actor cannot see stay where they are.
     *
     * @param  Collection<int, Media>  $selected
     * @return array{0: Collection<int, Media>, 1: int}
     */
    private function wholeGroups(User $actor, EventPhotoVersions $versions, Event $source, Collection $selected): array
    {
        $anchors = $selected->unique(fn (Media $photo): string => EventPhotoVersions::partitionKey($photo));
        abort_if($anchors->count() < 2, 422, __('These photos are already in one group. Select another photo or group to merge with it.'));
        $photos = $versions->visiblePhotos($actor)->where('media.event_id', $source->id)
            ->where(function (Builder $groups) use ($versions, $anchors): void {
                foreach ($anchors as $anchor) {
                    $groups->orWhere(fn (Builder $group) => $versions->inGroup($group, $anchor));
                }
            })->orderBy('media.id')->limit(1001)->lockForUpdate()->get();
        abort_if(! $actor->isAdmin() && $photos->contains(fn (Media $photo): bool => $photo->user_id !== $actor->id), 409,
            __('A selected group includes other people\'s versions. Ask an Event admin to merge it.'));

        return [$photos, $anchors->count()];
    }

    /** @return array<string,mixed> */
    private function audience(Event $event): array
    {
        return ['name' => $event->name, 'visibility' => $event->visibility->value,
            'original_downloads' => $event->original_downloads?->value ?? 'everyone'];
    }
}
