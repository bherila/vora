<?php

namespace App\Http\Controllers\Events;

use App\Enums\EventVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\EventSettingsRequest;
use App\Http\Requests\Events\EventUpdateRequest;
use App\Models\Event;
use App\Models\User;
use App\Services\Admin\AttendeeAccess;
use App\Services\Events\EventPresenter;
use App\Services\Events\EventSettings;
use App\Services\Events\GuestLinks;
use App\Support\BlockGraph;
use App\Support\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class EventAdminController extends Controller
{
    public function __construct(
        private readonly EventPresenter $presenter,
        private readonly AttendeeAccess $access,
    ) {}

    /** The Create event page (/events/new); it saves through store(). */
    public function create(Request $request): View
    {
        return $this->formPage($request, null);
    }

    /** The Edit event page (/events/{ulid}/edit); it saves through update(). */
    public function edit(Request $request, Event $event): View
    {
        return $this->formPage($request, $event->load('members:id'));
    }

    /**
     * The event form's bootstrap: the event as the events list presents it to
     * an admin (with member_ids), and the attendees the picker may offer:
     * everyone who can be added to an Event (AttendeeAccess::membershipBlocker),
     * including people with no Event yet, plus the Event's current members so
     * an admin can still see and remove one who no longer qualifies.
     * /api/events/attendees lists only the attendees a viewer can discover.
     */
    private function formPage(Request $request, ?Event $event): View
    {
        $memberIds = $event?->members->modelKeys() ?? [];
        $attendees = User::query()->where(fn ($users) => $users
            ->where(fn ($eligible) => $eligible->active()->whereNotNull('approved_at')
                ->whereNull('banned_at')->whereNotNull('email_verified_at'))
            ->orWhereIn('id', $memberIds));
        BlockGraph::visibleTo($attendees, $request->user(), 'users.id');

        return view('events.form', ['initialData' => ['eventForm' => [
            'event' => $event === null ? null : $this->presenter->summary($event, $request->user()),
            'attendees' => $attendees->orderBy('display_name')->orderBy('id')->get()
                // The age rule is computed per person, so it is applied here.
                ->filter(fn (User $user): bool => in_array($user->id, $memberIds, true) || $this->access->membershipBlocker($user) === null)
                ->map(fn (User $user): array => ['id' => $user->id, 'display_name' => $user->display_name])->values()->all(),
        ]]]);
    }

    public function store(EventUpdateRequest $request): JsonResponse
    {
        $event = $this->save($request, null);

        return response()->json(['success' => true, 'data' => $this->presenter->summary($event, $request->user())], 201);
    }

    public function update(EventUpdateRequest $request, Event $event): JsonResponse
    {
        $event = $this->save($request, $event);

        return response()->json(['success' => true, 'data' => $this->presenter->summary($event, $request->user())]);
    }

    public function settings(EventSettingsRequest $request, EventSettings $settings): JsonResponse
    {
        $settings->setFeaturedCuratorIds(array_map('intval', $request->validated('featured_curator_ids')));

        return response()->json(['success' => true, 'data' => $settings->payload($request->user())]);
    }

    private function save(EventUpdateRequest $request, ?Event $event): Event
    {
        $data = $request->validated();

        return DB::transaction(function () use ($request, $event, $data): Event {
            // Uploads lock the account before the event. Lock all FK parents in
            // id order before the event so membership edits use the same order.
            $ids = array_map('intval', $data['member_ids'] ?? []);
            $lockIds = array_unique([...$ids, $request->user()->id]);
            $users = User::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get();
            abort_unless($users->whereIn('id', $ids)->count() === count($ids), 422, __('An attendee no longer exists. Refresh and try again.'));
            $event = $event === null ? new Event : Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            // The same rule as Manage attendees: current members may stay or be
            // removed, and only people who qualify can be added.
            $current = $event->exists ? $event->members()->pluck('users.id')->all() : [];
            // Guests can join with the guest link while the form is open. The form says whom it
            // knew about, and anyone else stays.
            if (isset($data['known_member_ids'])) {
                $joined = array_diff($current, array_map('intval', $data['known_member_ids']));
                // Choosing who may see an Event that was open to everyone must not let in someone they did not see.
                abort_if($joined !== [] && $event->visibility === EventVisibility::Everyone && ($data['visibility'] ?? null) === EventVisibility::Specific->value,
                    409, __('Guests joined while this page was open. Reload it to choose who can see the event.'));
                $ids = array_values(array_unique([...$ids, ...$joined]));
            }
            foreach ($users->whereIn('id', array_diff($ids, $current)) as $added) {
                $blocker = $this->access->membershipBlocker($added);
                abort_if($blocker !== null, 422, Locales::sentences(__(':name can’t be added to an Event yet.', ['name' => $added->display_name]), $this->access->message($blocker ?? '')));
            }
            $fields = Arr::except($data, ['member_ids', 'known_member_ids']);
            foreach (['starts_at', 'ends_at'] as $field) {
                if (isset($fields[$field])) {
                    $fields[$field] = CarbonImmutable::parse($fields[$field])->utc();
                }
            }
            $event->fill($fields);
            if ($event->starts_at !== null && $event->ends_at !== null && $event->ends_at->lt($event->starts_at)) {
                throw ValidationException::withMessages(['ends_at' => __('The end must be after the start.')]);
            }
            // Rechecked under the lock: the rule needs both dates. Media
            // already in the Event stay, whatever the dates become.
            if ($event->capture_window_hours !== null && ($event->starts_at === null || $event->ends_at === null)) {
                throw ValidationException::withMessages(['capture_window_hours' => EventUpdateRequest::windowNeedsDates()]);
            }
            if (! $event->exists) {
                $event->created_by = $request->user()->id;
            }
            $event->save();
            if (array_key_exists('member_ids', $data)) {
                $event->members()->sync($ids);
                // An Event open to everyone has no guest list to be taken off.
                if ($event->visibility === EventVisibility::Specific) {
                    app(GuestLinks::class)->keepOut($event, array_diff($current, $ids));
                }
            }

            return $event->refresh()->load('members:id');
        });
    }
}
