<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventAttendeeDirectory;
use App\Services\Events\EventPresenter;
use App\Services\Events\EventSettings;
use App\Services\Media\MediaResponseService;
use App\Support\InstanceFeatures;
use App\Support\UserPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EventController extends Controller
{
    public function __construct(
        private readonly EventAccess $access,
        private readonly EventPresenter $presenter,
        private readonly EventSettings $settings,
        private readonly EventAttendeeDirectory $directory,
    ) {}

    public function page(Request $request, ?User $user = null): View|RedirectResponse
    {
        // Installed share-target workers still open the gallery with this flag.
        if ($request->routeIs('events.index') && $request->query('shared') === '1') {
            return redirect()->route('media.upload', ['to' => 'event', 'shared' => 1]);
        }

        // An attendee this account cannot discover answers as a missing one.
        abort_if($user !== null && ! $this->directory->canDiscover($request->user(), $user->id), 404, __('Not found.'));

        return view('events.index', ['initialData' => ['eventApp' => $this->settings->payload($request->user())]]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->access->visibleTo(Event::query(), $request->user());
        // An admin's rows carry the guest list; anyone else's only say whether they host the Event.
        $query->with($request->user()->isAdmin() ? 'members:id' : 'hosts:id');

        return response()->json([
            'success' => true,
            'data' => $query->orderBy('starts_at')->orderBy('id')->get()->map(fn (Event $event): array => $this->presenter->summary($event, $request->user())),
        ]);
    }

    public function attendees(Request $request, MediaResponseService $media): JsonResponse
    {
        $query = $this->directory->discoverableBy(User::query(), $request->user())->with('profilePicture');

        return response()->json([
            'success' => true,
            'data' => $query->orderBy('display_name')->orderBy('id')->get()->map(fn (User $user): array => [
                'id' => $user->id, 'display_name' => $user->display_name,
                ...(InstanceFeatures::enabled('chat') ? ['chat_id' => $user->public_ulid] : []),
                ...UserPresenter::avatar($user, $media, $request->user()),
            ]),
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->settings->payload($request->user())]);
    }
}
