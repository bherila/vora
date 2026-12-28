<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Models\EventGuestJoin;
use App\Models\EventGuestLink;
use App\Models\User;
use App\Services\Admin\AttendeeAccess;
use App\Services\Events\EventAccess;
use App\Services\Events\EventJoining;
use App\Services\Events\GuestLinks;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * The page an Event's guest link opens. It names the Event to anyone with a working link. Opening
 * it joins nothing, so a message app's link preview does not use up a place.
 */
class EventGuestJoinController extends Controller
{
    /** The code in the URL must not leak onward. */
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly GuestLinks $links,
        private readonly EventAccess $access,
        private readonly EventJoining $joining,
    ) {}

    public function open(Request $request, string $code): RedirectResponse|Response
    {
        $link = $this->links->find($code);
        $user = $request->user();
        if ($link !== null && $user instanceof User && ($answer = $this->known($request, $user, $link)) !== null) {
            return $answer;
        }
        if ($link === null || ! $link->works() || $link->full()) {
            return $this->page($request, null, 404);
        }
        if ($user === null) {
            // Someone who logs in instead of signing up comes back here to join.
            redirect()->setIntendedUrl(route('events.guest-link.open', ['code' => $code]));
        }

        return $this->page($request, $link);
    }

    public function join(Request $request, string $code): RedirectResponse|Response
    {
        $link = $this->links->find($code);
        /** @var User $user */
        $user = $request->user();
        if ($link !== null && ($answer = $this->known($request, $user, $link)) !== null) {
            return $answer;
        }
        abort_if(app(AttendeeAccess::class)->membershipBlocker($user) === AttendeeAccess::ACCOUNT_UNAVAILABLE, 403);
        try {
            if ($link === null || ! $this->links->join($user, $link)) {
                return $this->page($request, null, 404);
            }
        } catch (ApplicationInvitationException $refused) {
            Log::warning('An Event guest link could not be used.', ['link_id' => $link?->id, 'error' => $refused->error->value]);

            return $this->page($request, $link, 503, failed: true);
        }

        return $this->next($request, $link);
    }

    /** The answer for someone who can already open the Event, or was dealt with before. */
    private function known(Request $request, User $user, EventGuestLink $link): RedirectResponse|Response|null
    {
        if ($this->access->canView($user, $link->event)) {
            return redirect()->route('events.index', ['event_ulid' => $link->event?->ulid]);
        }
        $join = EventGuestJoin::query()->where('event_id', $link->event_id)->where('user_id', $user->id)->first();

        return match (true) {
            $join === null => null,
            $join->settled_at === null => $this->next($request, $link),
            // An organizer took them off the guest list.
            default => response()->view('events.unavailable', [], 404, self::PRIVATE_HEADERS),
        };
    }

    /** On to the Event, by way of whatever this account still has to do first. */
    private function next(Request $request, EventGuestLink $link): RedirectResponse
    {
        $this->joining->remember($request, (string) $link->event?->ulid);

        return redirect()->route('events.join.continue');
    }

    private function page(Request $request, ?EventGuestLink $link, int $status = 200, bool $failed = false): Response
    {
        return response()->view('events.guest-join', [
            'event' => $link?->event,
            'joinUrl' => $link === null ? null : route('events.guest-link.join', ['code' => $link->code]),
            'providerUrl' => $link === null ? null : $this->links->providerUrl($link),
            'signedIn' => $request->user() !== null,
            'failed' => $failed,
        ], $status, self::PRIVATE_HEADERS);
    }
}
