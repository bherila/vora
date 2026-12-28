<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Events\EventSlideshow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** An Event's live slideshow. The route binding admits only people who can see the Event. */
class EventSlideshowController extends Controller
{
    public function page(Event $event): View
    {
        return view('events.slideshow', ['event' => $event, 'initialData' => [
            'slideshow' => ['ulid' => $event->ulid, 'name' => $event->name],
        ]]);
    }

    /**
     * Polled by every open slideshow. No single counter covers what changes
     * this list (approvals, hiding, blocks, versions), so the ETag is taken
     * from the list itself: an unchanged poll still costs the query, but sends
     * nothing.
     */
    public function photos(Request $request, Event $event, EventSlideshow $slideshow): JsonResponse
    {
        $photos = $slideshow->photos($request->user(), $event);
        $etag = '"'.hash_hmac('sha256', 'event-slideshow:'.$event->id.':'.$request->user()->id.':'.json_encode($photos, JSON_THROW_ON_ERROR), (string) config('app.key')).'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, no-cache'];
        if ($request->header('If-None-Match') === $etag) {
            return response()->json(status: 304)->withHeaders($headers);
        }

        return response()->json(['success' => true, 'data' => $photos])->withHeaders($headers);
    }
}
