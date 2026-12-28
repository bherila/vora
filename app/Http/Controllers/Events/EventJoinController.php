<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Events\EventAccess;
use App\Services\Events\EventJoining;
use App\Services\Events\GuestLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EventJoinController extends Controller
{
    public function start(Request $request, string $ulid, EventJoining $joining): RedirectResponse
    {
        // Do not bind or look up an Event before admission. Hidden and missing
        // links have identical login/verification/approval behavior.
        $joining->remember($request, $ulid);

        return redirect()->route($request->user() ? 'events.join.continue' : 'login');
    }

    public function continue(Request $request, EventJoining $joining, EventAccess $access, GuestLinks $guestLinks): RedirectResponse|Response
    {
        $ulid = $joining->ulid($request);
        if ($ulid === null) {
            return redirect()->route('events.index');
        }

        $joining->forget($request);
        // A guest link they used may have waited for this account to be eligible.
        $guestLinks->settle($request->user());
        $event = $access->visibleTo(Event::query(), $request->user())->where('ulid', $ulid)->first();
        if ($event === null) {
            return response()->view('events.unavailable', [], 404);
        }

        return redirect()->route('events.index', ['event_ulid' => $event->ulid]);
    }
}
