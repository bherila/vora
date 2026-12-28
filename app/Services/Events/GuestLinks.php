<?php

namespace App\Services\Events;

use App\Enums\EventVisibility;
use App\Models\Event;
use App\Models\EventGuestJoin;
use App\Models\EventGuestLink;
use App\Models\User;
use App\Services\Admin\AttendeeAccess;
use App\Services\Auth\Concerns\ActsAtProvider;
use App\Services\Auth\ProviderInviteRules;
use App\Services\Auth\SignIn;
use App\Support\BlockGraph;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsClient;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use BWH\Auth\OAuth\Admissions\ApplicationCodeRedemption;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInviteCodes;
use BWH\Auth\OAuth\Invitations\CodeRedemption;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * One link per Event that signs guests up and puts them on its guest list (docs/event-instances.md,
 * "Guest links").
 *
 * The link is an invite code at the identity provider. The provider admits new people with it,
 * counts who used it and refuses it once it is used up, expired or revoked. Who used it reaches
 * vora in three ways, all idempotent: someone signed in here joins ({@see join()}), a sign-in reads
 * that person's own uses ({@see claim()}), and a scheduled read follows them all ({@see sync()}).
 * Each adds a person to the guest list once ({@see settle()}), when their account can join an Event.
 */
class GuestLinks
{
    use ActsAtProvider;

    public const DEFAULT_GUESTS = 150;

    /** More guests than this at one Event need a second link. The provider's limits expect no more. */
    public const MAX_GUESTS = 500;

    /** How long after an Event its link still works, unless the organizer picks another day. */
    public const DAYS_AFTER_EVENT = 7;

    /** Where the provider's record of code uses was last read up to. Losing it only means reading it again. */
    public const CURSOR_KEY = 'event-guest-links:redemption-cursor';

    /** Someone whose use was read here before their own sign-in is still taken to the Event this long after it. */
    private const JUST_USED_MINUTES = 10;

    /** Someone may first sign in here a while after using a link. */
    private const CLAIM_DAYS = 30;

    public function __construct(
        private readonly ApplicationInviteCodes $codes,
        private readonly ApplicationAdmissionsClient $admissions,
        private readonly AttendeeAccess $access,
    ) {}

    /** The Event's link, while it can be used. */
    public function current(Event $event): ?EventGuestLink
    {
        return EventGuestLink::query()->working()->where('event_id', $event->id)
            ->where('oauth_provider', SignIn::provider())->latest('id')->first();
    }

    /** The last day the link works, unless another is picked: in the Event's timezone. */
    public function defaultLastDay(Event $event): CarbonImmutable
    {
        $today = CarbonImmutable::now($event->timezone)->startOfDay();
        $over = $event->ends_at ?? $event->starts_at;
        $day = $over === null
            ? $today->addDays(30)
            : CarbonImmutable::instance($over)->setTimezone($event->timezone)->startOfDay()->addDays(self::DAYS_AFTER_EVENT);

        return $day->lessThan($today->addDay()) ? $today->addDays(self::DAYS_AFTER_EVENT) : $day;
    }

    /**
     * Make the Event's link, ending the one it has: a printed copy of the old one stops working.
     *
     * @param  int|null  $replaces  the link the organizer saw, null for none: never end another
     *
     * @throws ApplicationInvitationException
     */
    public function make(User $actor, Event $event, int $guests, CarbonInterface $until, ?int $replaces): EventGuestLink
    {
        $subject = $this->subject($actor);

        return $this->alone($event, function (Lock $lock) use ($subject, $actor, $event, $guests, $until, $replaces): EventGuestLink {
            $this->mustBeCurrent($event, $replaces);
            // The old link ends first, so a failure here never leaves two that work.
            $this->end($subject, $event);
            $made = $this->call(fn () => $this->codes->createCode($subject, $guests, label: mb_substr('Guest link: '.$event->name, 0, 120),
                expiresAt: $until->toDateTimeImmutable(), payload: ['event' => $event->ulid]));
            try {
                // A slow provider can outlast the lock, and someone else may have made a link since.
                abort_unless($lock->isOwnedByCurrentProcess(), 409, $this->changedMeanwhile());
                $link = (new EventGuestLink)->forceFill([
                    'event_id' => $event->id, 'oauth_provider' => SignIn::provider(), 'provider_code_id' => $made->code->id,
                    'code_hash' => EventGuestLink::hash($made->plaintext), 'code' => $made->plaintext,
                    'max_uses' => $made->code->maxUses, 'expires_at' => $until, 'created_by' => $actor->id,
                ]);
                $link->save();
            } catch (Throwable $failure) {
                // Nobody has the code yet; do not leave one at the provider that vora does not know.
                rescue(fn () => $this->codes->revokeCode($subject, $made->code->id));

                throw $failure;
            }

            return $link;
        });
    }

    /**
     * End the Event's link. Guests who already joined stay.
     *
     * @param  int|null  $link  the link the organizer saw: never end another
     * @return bool whether there was one
     *
     * @throws ApplicationInvitationException
     */
    public function turnOff(User $actor, Event $event, ?int $link): bool
    {
        $subject = $this->subject($actor);

        return $this->alone($event, function () use ($subject, $event, $link): bool {
            $this->mustBeCurrent($event, $link);

            return $this->end($subject, $event);
        });
    }

    /** Bring the current link's count up to date for the organizer's page, at most every ten seconds. */
    public function refresh(User $viewer, EventGuestLink $link): void
    {
        $subject = ProviderInviteRules::subject($viewer);
        if ($subject === null || ! Cache::add('event-guest-link-refreshed:'.$link->id, true, 10)) {
            return;
        }
        try {
            $code = collect($this->call(fn (): array => $this->codes->codes($subject)))->firstWhere('id', $link->provider_code_id);
        } catch (ApplicationInvitationException $failure) {
            Log::warning('The provider did not report an Event guest link.', ['link_id' => $link->id, 'error' => $failure->error->value]);

            return;
        }
        if ($code === null) {
            return;
        }
        $link->forceFill(['uses' => $code->uses]);
        in_array($code->status, ['revoked', 'expired'], true) ? $link->end() : $link->save();
    }

    /** The link a code belongs to, over or not: whoever used it may open it again. */
    public function find(#[SensitiveParameter] string $code): ?EventGuestLink
    {
        return EventGuestLink::query()->where('code_hash', EventGuestLink::hash($code))
            ->where('oauth_provider', SignIn::provider())->with('event')->first();
    }

    /** Where someone without an account here signs up with the link. */
    public function providerUrl(EventGuestLink $link): string
    {
        return rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').'/codes?'.http_build_query(['code' => $link->code]);
    }

    /**
     * Use the link for someone signed in here. False when it is over.
     *
     * @throws ApplicationInvitationException
     */
    public function join(User $user, EventGuestLink $link): bool
    {
        if (! $link->works()) {
            return false;
        }
        $subject = $this->subject($user);
        try {
            $redeemed = $this->call(fn (): CodeRedemption => $this->codes->redeem($subject, (string) $link->code));
        } catch (ApplicationInvitationException $refused) {
            if ($refused->error === ApplicationInvitationError::InvalidCode) {
                return false;
            }

            throw $refused;
        }
        if ($redeemed->codeId !== $link->provider_code_id) {
            return false;
        }
        $this->record($user, $link, now());
        $this->settle($user);

        return true;
    }

    /**
     * Read which links this person used at the provider, and add them to those guest lists. Called
     * at sign-in, which a provider outage must not stop: the scheduled read catches up.
     *
     * @return Event|null the Event they just joined, to open next
     */
    public function claim(User $user): ?Event
    {
        $subject = ProviderInviteRules::subject($user);
        if ($subject === null || ! app(EventAccess::class)->enabled() || ! EventGuestLink::query()->where('oauth_provider', SignIn::provider())
            ->where('expires_at', '>', now()->subDays(self::CLAIM_DAYS))->exists()) {
            return null;
        }
        $joined = null;
        try {
            $used = collect($this->admissions->redemptionsFor($subject));
            $links = $this->links($used);
            foreach ($used as $redemption) {
                $link = $links->get($redemption->codeId);
                if ($link !== null && ($this->record($user, $link, $redemption->redeemedAt)
                    || $redemption->redeemedAt > now()->subMinutes(self::JUST_USED_MINUTES))) {
                    $joined = $link->event;
                }
            }
        } catch (ApplicationAdmissionsUnavailable|InvalidArgumentException $unavailable) {
            if ($unavailable instanceof ApplicationAdmissionsUnavailable) {
                // The scheduled read may have passed this use before the account existed: read it all again.
                Cache::forget(self::CURSOR_KEY);
            }
            Log::warning('The Event guest links a person used could not be read.', [
                'user_id' => $user->id, 'reason' => $unavailable instanceof ApplicationAdmissionsUnavailable ? $unavailable->reason : 'subject',
            ]);
        }
        $this->settle($user);

        return $joined;
    }

    /**
     * Put this person on every guest list they are waiting for, if their account can join an Event:
     * a new guest must give a birth date first, for example.
     */
    public function settle(User $user): void
    {
        if (! $this->waiting()->where('user_id', $user->id)->exists()) {
            return;
        }
        DB::transaction(function () use ($user): void {
            // Match uploads and Event editing: lock the attendee before Events.
            $guest = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if ($guest === null || $this->access->membershipBlocker($guest) !== null) {
                return;
            }
            foreach ($this->waiting()->where('user_id', $guest->id)->orderBy('event_id')->pluck('event_id') as $eventId) {
                $event = Event::query()->whereKey($eventId)->lockForUpdate()->first();
                // Read again under the Event's lock: an organizer may have just removed this person.
                $join = $this->waiting()->where('user_id', $guest->id)->where('event_id', $eventId)->lockForUpdate()->first();
                if ($event === null || $join === null) {
                    continue;
                }
                $event->members()->syncWithoutDetaching([$guest->id]);
                $join->forceFill(['settled_at' => now()])->save();
            }
        }, attempts: 3); // Saving the Event form locks the Event first, then this person's row.
    }

    /**
     * People an organizer took off the guest list: no link adds them again. An organizer still can.
     * Call it in the transaction that removes them.
     *
     * @param  array<int, int>  $userIds
     */
    public function keepOut(Event $event, array $userIds): void
    {
        $now = now();
        foreach (array_chunk(array_values($userIds), 200) as $ids) {
            EventGuestJoin::query()->upsert(array_map(fn (int $id): array => [
                'event_id' => $event->id, 'user_id' => $id, 'settled_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ], $ids), ['event_id', 'user_id'], ['settled_at', 'updated_at']);
        }
    }

    /**
     * Everyone who used one of the Event's links, newest first. Like the guest list, it leaves
     * out anyone a host blocked or was blocked by.
     *
     * @return array{total: int, guests: list<array{id: int, display_name: string, joined_at: ?string, state: string}>}
     */
    public function guests(User $viewer, Event $event, int $limit = 100): array
    {
        $joins = EventGuestJoin::query()->where('event_id', $event->id)->whereNotNull('joined_at')
            ->whereIn('user_id', BlockGraph::visibleTo(User::query(), $viewer, 'users.id')->select('users.id'));
        $total = (clone $joins)->count();
        $page = $joins->with('user')->orderByDesc('joined_at')->orderByDesc('id')->limit($limit)->get();
        $open = $event->visibility === EventVisibility::Everyone;
        $members = $event->members()->whereIn('users.id', $page->pluck('user_id'))->pluck('users.id')->all();

        return ['total' => $total, 'guests' => $page->map(function (EventGuestJoin $join) use ($members, $open): array {
            /** @var User $guest */
            $guest = $join->user;

            return [
                'id' => $guest->id,
                'display_name' => $guest->display_name ?: $guest->name,
                'joined_at' => $join->joined_at?->toIso8601String(),
                'state' => match (true) {
                    in_array($guest->id, $members, true), $open && $join->settled_at !== null => 'joined',
                    $join->settled_at !== null => 'removed',
                    $guest->birth_date === null && $this->access->membershipBlocker($guest) !== null => 'needs_birth_date',
                    default => 'waiting',
                },
            ];
        })->values()->all()];
    }

    /**
     * Forget the codes of links that have expired, follow the provider's record of who used which,
     * and add everyone whose account can join an Event by now.
     *
     * @return int how many uses were read
     *
     * @throws ApplicationAdmissionsUnavailable
     */
    public function sync(int $maxPages = 20): int
    {
        EventGuestLink::query()->where('active', true)->where('expires_at', '<=', now())->get()->each->end();

        try {
            return $this->readUses($maxPages);
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            // Keeps the schedule trying, also once the last link is over ({@see hasWork()}).
            Cache::forget(self::CURSOR_KEY);

            throw $unavailable;
        } finally {
            foreach ($this->waiting()->distinct()->pluck('user_id') as $id) {
                $guest = User::query()->find($id);
                if ($guest !== null && $this->access->membershipBlocker($guest) === null) {
                    $this->settle($guest);
                }
            }
        }
    }

    /** Whether the scheduled read may find someone to add: a link works, a use is unread or a guest is waiting. */
    public function hasWork(): bool
    {
        return EventGuestLink::query()->where('active', true)->exists()
            || $this->waiting()->whereHas('user')->exists()
            || (Cache::missing(self::CURSOR_KEY) && EventGuestLink::query()->where('expires_at', '>', now()->subDays(self::CLAIM_DAYS))->exists());
    }

    /** @throws ApplicationAdmissionsUnavailable */
    private function readUses(int $maxPages): int
    {
        $after = max(0, (int) Cache::get(self::CURSOR_KEY, 0));
        $read = 0;
        for ($pages = 0; $pages < $maxPages; $pages++) {
            $page = $this->admissions->redemptions($after, ApplicationAdmissionsClient::MAX_LIMIT);
            if ($page->redemptions === []) {
                Cache::forever(self::CURSOR_KEY, $after);
                break;
            }
            $links = $this->links(collect($page->redemptions));
            $people = User::query()->where('oauth_provider', SignIn::provider())
                ->whereIn('oauth_subject', array_unique(array_column($page->redemptions, 'subject')))->get()->keyBy('oauth_subject');
            foreach ($page->redemptions as $redemption) {
                $link = $links->get($redemption->codeId);
                // Someone without an account here yet is added at their first sign-in.
                $person = $people->get($redemption->subject);
                if ($link !== null && $person !== null) {
                    $this->record($person, $link, $redemption->redeemedAt);
                }
                $after = $redemption->id;
                $read++;
            }
            Cache::forever(self::CURSOR_KEY, $after);
            if ($page->nextAfter === null) {
                break;
            }
        }

        return $read;
    }

    /**
     * The links these uses belong to, by the provider's code id.
     *
     * @param  Collection<int, ApplicationCodeRedemption>  $used
     * @return Collection<int, EventGuestLink>
     */
    private function links(Collection $used): Collection
    {
        return EventGuestLink::query()->where('oauth_provider', SignIn::provider())
            ->whereIn('provider_code_id', $used->pluck('codeId')->unique()->values())->with('event')->get()->keyBy('provider_code_id')->toBase();
    }

    /** Remember that this person used the link. False when they are already known to this Event. */
    private function record(User $user, EventGuestLink $link, DateTimeInterface $at): bool
    {
        $now = now();

        return EventGuestJoin::query()->insertOrIgnore([
            'event_id' => $link->event_id, 'user_id' => $user->id, 'event_guest_link_id' => $link->id,
            'joined_at' => CarbonImmutable::instance($at)->setTimezone(date_default_timezone_get())->toDateTimeString(),
            'created_at' => $now, 'updated_at' => $now,
        ]) > 0;
    }

    /** @return Builder<EventGuestJoin> */
    private function waiting(): Builder
    {
        return EventGuestJoin::query()->whereNull('settled_at');
    }

    /** @throws ApplicationInvitationException */
    private function end(string $subject, Event $event): bool
    {
        $links = EventGuestLink::query()->where('event_id', $event->id)->where('active', true)->get();
        foreach ($links as $link) {
            if ($link->oauth_provider === SignIn::provider()) {
                try {
                    $this->call(fn () => $this->codes->revokeCode($subject, $link->provider_code_id));
                } catch (ApplicationInvitationException $refused) {
                    // One the provider does not have cannot be used either.
                    if ($refused->error !== ApplicationInvitationError::CodeNotFound) {
                        throw $refused;
                    }
                }
            }
            $link->end();
        }

        return $links->isNotEmpty();
    }

    /**
     * One change to an Event's link at a time, without holding a database lock during a request.
     *
     * @template T
     *
     * @param  Closure(Lock): T  $change
     * @return T
     */
    private function alone(Event $event, Closure $change): mixed
    {
        // Longer than the few provider requests a change makes.
        $lock = Cache::lock('event-guest-link:'.$event->id, max(60, 6 * (int) config('bherila-auth.application_invitations.timeout_seconds')));
        abort_unless($lock instanceof Lock, 500);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            abort(409, $this->changedMeanwhile());
        }
        try {
            return $change($lock);
        } finally {
            $lock->release();
        }
    }

    /** What the organizer confirmed was about the link on their page, not one made since. */
    private function mustBeCurrent(Event $event, ?int $seen): void
    {
        abort_unless($this->current($event)?->id === $seen, 409, $this->changedMeanwhile());
    }

    private function changedMeanwhile(): string
    {
        return __('Someone else is changing this link. Reload the page and try again.');
    }
}
