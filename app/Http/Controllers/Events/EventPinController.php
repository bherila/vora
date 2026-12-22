<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\EventPinsRequest;
use App\Models\Event;
use App\Services\Events\EventMediaItems;
use App\Services\Events\EventPins;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The items organizers keep above an Event's gallery. */
final class EventPinController extends Controller
{
    public function __construct(
        private readonly EventPins $pins,
        private readonly EventMediaItems $items,
    ) {}

    public function index(Request $request, Event $event): JsonResponse
    {
        $viewer = $request->user();

        return response()->json(['success' => true, 'data' => $this->items->present($viewer, $this->pins->visibleTo($viewer, $event))]);
    }

    public function update(EventPinsRequest $request, Event $event): JsonResponse
    {
        $this->pins->change($request->user(), $event, $request->validated('action'), $request->files());

        return $this->index($request, $event);
    }
}
