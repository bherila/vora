<?php

namespace App\Services\Auth;

use App\Models\User;
use BWH\Auth\OAuth\Admissions\ApplicationAdmission;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsClient;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The invite tree's edges from the identity provider's admissions (docs/provider-invites.md).
 *
 * The provider records how each person first gained access to this application, and who invited
 * them: by an invitation this installation asked for, one sent from the provider, or a code with
 * an owner. Only that first admission counts, so an edge is set once and never moved: an account
 * that already has an inviter (from an invite link here, or an earlier admission) keeps it. An
 * edge that would close a cycle is refused. Each place that reads admissions is idempotent:
 * sign-in reads the person's own, and a scheduled read follows the whole feed.
 */
final class InviteLineage
{
    /** Where the feed was last read up to. Losing it only means reading the feed again. */
    public const CURSOR_KEY = 'invite-lineage:admission-cursor';

    /** Longer than any real chain of invitations; a walk this long is treated as a cycle. */
    private const MAX_DEPTH = 10_000;

    public function __construct(private ApplicationAdmissionsClient $admissions) {}

    public static function enabled(): bool
    {
        return (bool) (config('provider-invites.lineage') ?? ProviderInviteRules::enabled());
    }

    /**
     * Link this person to whoever the provider says invited them, if neither is linked yet. False
     * when the provider could not be read (logged).
     */
    public function linkFromAdmission(User $user): bool
    {
        if ($user->invited_by_user_id !== null || $user->oauth_provider !== SignIn::provider()
            || ! is_string($user->oauth_subject) || $user->oauth_subject === '') {
            return true;
        }

        try {
            $admission = $this->admissions->forSubject($user->oauth_subject);
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            Log::warning('The provider admission for a person could not be read.', ['user_id' => $user->id, 'reason' => $unavailable->reason]);

            return false;
        }

        if ($admission?->invitedBy !== null) {
            $inviter = $this->account($admission->invitedBy);
            if ($inviter !== null) {
                $this->link($user, $inviter);
            }
        }

        return true;
    }

    /**
     * Read the admission feed onward from where the last read stopped, linking everyone whose
     * inviter also has an account here. Someone whose inviter has none yet is linked at their own
     * next sign-in instead ({@see linkFromAdmission()}).
     *
     * @return int how many admissions were read
     *
     * @throws ApplicationAdmissionsUnavailable
     */
    public function syncFeed(int $maxPages = 20): int
    {
        $after = max(0, (int) Cache::get(self::CURSOR_KEY, 0));
        $read = 0;

        for ($pages = 0; $pages < $maxPages; $pages++) {
            $page = $this->admissions->page($after, ApplicationAdmissionsClient::MAX_LIMIT);
            if ($page->admissions === []) {
                break;
            }

            $subjects = [];
            foreach ($page->admissions as $admission) {
                $subjects[] = $admission->subject;
                if ($admission->invitedBy !== null) {
                    $subjects[] = $admission->invitedBy;
                }
            }
            $accounts = User::withTrashed()->where('oauth_provider', SignIn::provider())
                ->whereIn('oauth_subject', array_values(array_unique($subjects)))->get()->keyBy('oauth_subject');

            foreach ($page->admissions as $admission) {
                $this->linkAdmission($admission, $accounts->get($admission->subject), $admission->invitedBy === null ? null : $accounts->get($admission->invitedBy));
                $after = $admission->id;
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
     * Set the edge from this person to their inviter, unless they already have one or it would
     * close a cycle. Returns whether it was set.
     */
    public function link(User $user, User $inviter): bool
    {
        if ($user->id === $inviter->id) {
            return false;
        }

        return DB::transaction(function () use ($user, $inviter): bool {
            $locked = User::withTrashed()->lockForUpdate()->find($user->id);
            if ($locked === null || $locked->invited_by_user_id !== null || $this->descendsFrom($inviter->id, $locked->id)) {
                return false;
            }
            $locked->forceFill(['invited_by_user_id' => $inviter->id])->save();
            $user->setAttribute('invited_by_user_id', $inviter->id);

            return true;
        });
    }

    private function linkAdmission(ApplicationAdmission $admission, ?User $user, ?User $inviter): void
    {
        if ($user instanceof User && $inviter instanceof User && $user->invited_by_user_id === null) {
            $this->link($user, $inviter);
        }
    }

    /** Whether `$userId` is `$ancestorId` or someone it invited, directly or not. */
    private function descendsFrom(int $userId, int $ancestorId): bool
    {
        $seen = [];
        for ($current = $userId, $depth = 0; $current !== null; $depth++) {
            if ($current === $ancestorId || isset($seen[$current]) || $depth >= self::MAX_DEPTH) {
                return true;
            }
            $seen[$current] = true;
            $next = User::withTrashed()->whereKey($current)->value('invited_by_user_id');
            $current = $next === null ? null : (int) $next;
        }

        return false;
    }

    private function account(string $subject): ?User
    {
        return User::withTrashed()->where('oauth_provider', SignIn::provider())->where('oauth_subject', $subject)->first();
    }
}
