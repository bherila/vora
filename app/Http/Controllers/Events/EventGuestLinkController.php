<?php

namespace App\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Http\Requests\Events\EventGuestLinkRequest;
use App\Models\Event;
use App\Models\EventGuestLink;
use App\Services\Admin\AdminActivityLog;
use App\Services\Events\EventAccess;
use App\Services\Events\GuestLinks;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** The page where an organizer makes, copies, prints and turns off an Event's guest link. */
class EventGuestLinkController extends Controller
{
    public function __construct(
        private readonly GuestLinks $links,
        private readonly EventAccess $access,
        private readonly AdminActivityLog $activity,
    ) {}

    public function page(Request $request, Event $event): Response
    {
        return $this->view($request, $event, 'events.guest-link');
    }

    /** A sheet with the QR code, to print or show on a screen. */
    public function card(Request $request, Event $event): Response
    {
        return $this->view($request, $event, 'events.guest-link-card');
    }

    public function show(Request $request, Event $event): JsonResponse
    {
        $this->authorizeManager($request, $event);

        return $this->answer($request, $event);
    }

    public function store(EventGuestLinkRequest $request, Event $event): JsonResponse
    {
        try {
            $this->links->make($request->user(), $event, (int) $request->validated('max_uses'), $request->until(), $request->replaces());
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }
        $this->activity->record($request, AdminActivityLog::GUEST_LINK_MADE, null, [
            'event' => $event->ulid, 'max_uses' => (int) $request->validated('max_uses'), 'last_day' => $request->validated('last_day'),
        ]);

        return $this->answer($request, $event, 201);
    }

    public function destroy(Request $request, Event $event): JsonResponse
    {
        $this->authorizeManager($request, $event);
        try {
            $ended = $this->links->turnOff($request->user(), $event, $request->integer('link') ?: null);
        } catch (ApplicationInvitationException $refused) {
            return $this->refused($refused);
        }
        if ($ended) {
            $this->activity->record($request, AdminActivityLog::GUEST_LINK_TURNED_OFF, null, ['event' => $event->ulid]);
        }

        return $this->answer($request, $event);
    }

    private function authorizeManager(Request $request, Event $event): void
    {
        abort_unless($this->access->canManage($request->user(), $event), 403);
    }

    private function view(Request $request, Event $event, string $view): Response
    {
        $this->authorizeManager($request, $event);

        // The page holds the link, which lets people in.
        return response()->view($view, ['initialData' => ['guestLink' => $this->payload($request, $event)]])
            ->header('Cache-Control', 'private, no-store');
    }

    private function answer(Request $request, Event $event, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->payload($request, $event)], $status)
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, Event $event): array
    {
        $link = $this->links->current($event);
        // Reading the page asks the provider for the count; a link just made has none.
        if ($link !== null && $request->isMethod('GET')) {
            $this->links->refresh($request->user(), $link);
        }

        return [
            'event' => [
                'ulid' => $event->ulid, 'name' => $event->name, 'timezone' => $event->timezone,
                'starts_at' => $event->starts_at?->toIso8601String(), 'ends_at' => $event->ends_at?->toIso8601String(),
            ],
            'link' => $link === null || ! $link->works() ? null : $this->link($link),
            'defaults' => [
                'max_uses' => $link->max_uses ?? GuestLinks::DEFAULT_GUESTS,
                'last_day' => ($link === null ? $this->links->defaultLastDay($event) : $link->expires_at->setTimezone($event->timezone))->toDateString(),
            ],
            'max_guests' => GuestLinks::MAX_GUESTS,
            ...$this->links->guests($request->user(), $event),
        ];
    }

    /** @return array<string, mixed> */
    private function link(EventGuestLink $link): array
    {
        return [
            // What a request to replace it or turn it off names.
            'id' => $link->id,
            'url' => route('events.guest-link.open', ['code' => $link->code]),
            'max_uses' => $link->max_uses,
            'uses' => $link->uses,
            'expires_at' => $link->expires_at->toIso8601String(),
        ];
    }

    private function refused(ApplicationInvitationException $refused): JsonResponse
    {
        [$status, $message] = match ($refused->error) {
            ApplicationInvitationError::ActorNotEligible => [403, __('Your sign-in account cannot make a guest link for this site.')],
            ApplicationInvitationError::RateLimited => [429, __('Too many changes for now. Try again later.')],
            ApplicationInvitationError::AdministrationNotEnabled, ApplicationInvitationError::AccessListInactive,
            ApplicationInvitationError::ApplicationNotEnabled, ApplicationInvitationError::NotConfigured,
            ApplicationInvitationError::InvalidConfiguration, ApplicationInvitationError::TokenRefused => [503, __('Guest links aren’t set up yet. Ask an administrator to turn on invitations at the sign-in provider.')],
            default => [503, __('The sign-in provider is unavailable. Try again shortly.')],
        };
        if ($status === 503) {
            Log::warning('An Event guest link request failed.', ['error' => $refused->error->value, 'status' => $refused->status]);
        }
        $response = response()->json(['success' => false, 'message' => $message], $status);
        if ($refused->retryAfter !== null) {
            $response->header('Retry-After', (string) $refused->retryAfter);
        }

        return $response;
    }
}
