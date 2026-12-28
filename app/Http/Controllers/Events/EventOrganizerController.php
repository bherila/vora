<?php

namespace App\Http\Controllers\Events;

use App\Enums\EventVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\EventAttendeeAccessRequest;
use App\Http\Requests\Events\EventOrganizerIndexRequest;
use App\Models\Event;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use App\Services\Admin\AttendeeAccess;
use App\Services\Events\GuestLinks;
use App\Support\PaginationMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class EventOrganizerController extends Controller
{
    public function __construct(private readonly AttendeeAccess $access) {}

    public function page(): View
    {
        return view('events.organizer');
    }

    public function index(EventOrganizerIndexRequest $request): JsonResponse
    {
        $query = User::query()->orderBy('display_name')->orderBy('id');
        $this->access->search($query, (string) $request->validated('search', ''));
        if ($request->validated('status') === 'pending') {
            $this->access->pending($query);
        } elseif ($request->validated('status') === 'approved') {
            $query->whereNotNull('approved_at')->active();
        }
        $page = $query->paginate(30);
        // Fetch memberships only for this page, rather than loading every
        // event's complete attendee list into the organizer response.
        $memberships = DB::table('event_user')->join('events', 'events.id', '=', 'event_user.event_id')
            ->where('events.visibility', EventVisibility::Specific->value)
            ->whereIn('event_user.user_id', $page->getCollection()->modelKeys())
            ->select('event_user.user_id', 'events.ulid')->get()->groupBy('user_id');

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (User $user): array => $this->attendee($user,
                $memberships->get($user->id, collect())->pluck('ulid')->all())),
            'events' => Event::query()->orderBy('name')->orderBy('id')->get(['ulid', 'name', 'visibility']),
            'meta' => PaginationMeta::from($page),
        ]);
    }

    public function access(EventAttendeeAccessRequest $request, User $user): JsonResponse
    {
        $selected = $request->validated('event_ulids');
        DB::transaction(function () use ($request, $user, $selected): void {
            // Match uploads and Event editing: lock the attendee before Events.
            $attendee = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $events = Event::query()->where('visibility', EventVisibility::Specific)->orderBy('id')->lockForUpdate()->get();
            // Recheck after locking: visibility may have changed since validation.
            abort_unless(count(array_intersect($selected, $events->pluck('ulid')->all())) === count($selected),
                422, __('An Event changed. Refresh the attendee list and try again.'));
            // Removing access is always allowed. Adding it needs an account that
            // could be approved today and has been.
            $memberOf = DB::table('event_user')->where('user_id', $attendee->id)
                ->whereIn('event_id', $events->modelKeys())->pluck('event_id')->all();
            $current = $events->whereIn('id', $memberOf)->pluck('ulid')->all();
            if (array_diff($selected, $current) !== []) {
                $blocker = $this->access->membershipBlocker($attendee);
                abort_if($blocker !== null, 422, $this->access->message($blocker ?? ''));
            }
            foreach ($events as $event) {
                if (in_array($event->ulid, $selected, true)) {
                    $event->members()->syncWithoutDetaching([$attendee->id]);
                } else {
                    $event->members()->detach($attendee->id);
                    if (in_array($event->ulid, $current, true)) {
                        app(GuestLinks::class)->keepOut($event, [$attendee->id]);
                    }
                }
            }
            $added = array_values(array_diff($selected, $current));
            $removed = array_values(array_diff($current, $selected));
            if ($added !== [] || $removed !== []) {
                app(AdminActivityLog::class)->record($request, AdminActivityLog::EVENT_ACCESS_CHANGED, $attendee, [
                    'added' => $added,
                    'removed' => $removed,
                ]);
            }
        });

        return response()->json(['success' => true]);
    }

    /** @param list<string> $memberships
     * @return array<string, mixed>
     */
    private function attendee(User $user, array $memberships): array
    {
        $reason = $this->access->approvalBlocker($user);

        return [
            'id' => $user->id, 'display_name' => $user->display_name, 'email' => $user->email,
            'is_admin' => $user->isAdmin(),
            'approved' => $user->isApproved(), 'blocked_reason' => $reason,
            'can_approve' => ! $user->isApproved() && $reason === null,
            'can_manage_access' => $user->isApproved() && $reason === null,
            'event_ulids' => $memberships,
            'event_uploads_auto_approved' => (bool) $user->event_uploads_auto_approved,
        ];
    }
}
