<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\AddEventGuestRequest;
use App\Http\Requests\Events\EventGuestIndexRequest;
use App\Models\Event;
use App\Models\User;
use App\Services\Events\EventGuests;
use App\Services\Events\EventPresenter;
use App\Services\Media\MediaResponseService;
use App\Support\PaginationMeta;
use App\Support\UserPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * One Event's guest list, for its hosts and administrators. It names people as
 * the Attendees directory does and never shows an email address.
 */
final class EventGuestController extends Controller
{
    public function __construct(private readonly EventGuests $guests) {}

    public function page(Request $request, Event $event, EventPresenter $presenter): View
    {
        return view('events.guests', ['initialData' => ['eventGuests' => [
            'event' => $presenter->summary($event, $request->user()),
        ]]]);
    }

    public function index(EventGuestIndexRequest $request, Event $event, MediaResponseService $media): JsonResponse
    {
        $viewer = $request->user();
        $page = $this->guests->list($viewer, $event, (string) $request->validated('search', ''))->paginate(30);
        $hosts = $event->hosts()->whereIn('users.id', $page->getCollection()->modelKeys())->pluck('users.id')->flip();

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (User $guest): array => [
                'id' => $guest->id, 'display_name' => $guest->display_name,
                'is_host' => $hosts->has($guest->id),
                'can_remove' => $viewer->isAdmin() || ! $hosts->has($guest->id),
                ...UserPresenter::avatar($guest, $media, $viewer),
            ]),
            'meta' => PaginationMeta::from($page),
        ]);
    }

    public function store(AddEventGuestRequest $request, Event $event): JsonResponse
    {
        $guest = $this->guests->add($request, $event, $request->validated('email'));

        return response()->json(['success' => true, 'data' => ['id' => $guest->id, 'display_name' => $guest->display_name]], 201);
    }

    public function destroy(Request $request, Event $event, int $user): JsonResponse
    {
        $this->guests->remove($request, $event, $user);

        return response()->json(['success' => true]);
    }
}
