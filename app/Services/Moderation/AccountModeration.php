<?php

namespace App\Services\Moderation;

use App\Enums\AppealReview;
use App\Models\HeldAppeal;
use App\Models\User;
use App\Services\Chat\ChatState;
use App\Support\LogRetention;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Account-level moderation shared by Admin → Users and Admin → Reports, so a
 * ban or legal hold works the same from either page.
 *
 * A ban's reason is shown to the person on their ban notice; the notes on a
 * legal hold and on an appeal's review are for admins only.
 *
 * Bans and scoped restrictions share one appeal per account. Everything that
 * writes it takes the account's row lock first, so an appeal sent while an
 * admin closes or clears the previous one is never lost.
 *
 * Clearing or replacing an appeal on an account under legal hold keeps a copy
 * for admins (HeldAppeal) until the hold is lifted.
 */
final class AccountModeration
{
    /** The appeal and its review go together. */
    private const array NO_APPEAL = [
        'ban_appeal_message' => null,
        'ban_appeal_at' => null,
        'ban_appeal_reviewed_at' => null,
        'ban_appeal_reviewed_by_user_id' => null,
        'ban_appeal_review_note' => null,
    ];

    public function __construct(private readonly ChatState $chatState) {}

    /** @param string|null $reasonShownToPerson Shown on the person's ban notice. */
    public function ban(User $target, User $actor, ?string $reasonShownToPerson, bool $hideContent): void
    {
        $this->locked($target, function () use ($target, $actor, $reasonShownToPerson, $hideContent): void {
            if (! $target->isBanned()) {
                $this->beginSanction($target);
            }
            $target->forceFill([
                'banned_at' => now(),
                'banned_by_user_id' => $actor->id,
                'ban_reason' => $this->clean($reasonShownToPerson),
                'ban_hides_content' => $hideContent,
            ])->saveOrFail();
        });
        $this->chatState->touchUserAndPeers($target);
    }

    /** Lift a ban. Clears the ban state and any recorded appeal. */
    public function unban(User $target): void
    {
        $this->locked($target, function () use ($target): void {
            $this->keepIfHeld($target);
            $target->forceFill([
                'banned_at' => null,
                'banned_by_user_id' => null,
                'ban_reason' => null,
                'ban_hides_content' => false,
                ...self::NO_APPEAL,
            ])->save();
        });
        $this->chatState->touchUserAndPeers($target);
    }

    /**
     * Call before adding a sanction to the account. An appeal that still waits
     * stays for an admin to answer. One that was answered, or was left behind by
     * an expired restriction, says nothing about the new sanction, so it goes.
     */
    public function beginSanction(User $target): void
    {
        $this->locked($target, function () use ($target): void {
            if (! $target->hasAppealWaiting()) {
                $this->keepIfHeld($target);
                $target->forceFill(self::NO_APPEAL)->save();
            }
        });
    }

    /** Call after lifting a restriction: the appeal goes with the last sanction. */
    public function endSanction(User $target): void
    {
        $this->locked($target, function () use ($target): void {
            if (! $target->isUnderSanction()) {
                $this->keepIfHeld($target);
                $target->forceFill(self::NO_APPEAL)->save();
            }
        });
    }

    /**
     * Store the person's appeal, replacing any earlier one. It waits for an
     * admin again even when the earlier one was already answered.
     *
     * @return bool false when there is no sanction to appeal
     */
    public function submitAppeal(User $person, string $message): bool
    {
        return $this->locked($person, function () use ($person, $message): bool {
            if (! $person->isUnderSanction()) {
                return false;
            }
            $this->keepIfHeld($person);
            $person->forceFill([
                ...self::NO_APPEAL,
                'ban_appeal_message' => $message,
                'ban_appeal_at' => now(),
            ])->saveOrFail();

            return true;
        });
    }

    /**
     * Close the appeal and keep the sanction.
     *
     * @param  string  $version  {@see User::appealVersion()} of the appeal the admin read
     * @param  string|null  $note  For admins only.
     */
    public function upholdAppeal(User $target, User $actor, string $version, ?string $note): AppealReview
    {
        return $this->locked($target, function () use ($target, $actor, $version, $note): AppealReview {
            if (! $target->hasAppealWaiting()) {
                return AppealReview::NotWaiting;
            }
            if (! hash_equals((string) $target->appealVersion(), $version)) {
                return AppealReview::Changed;
            }
            $target->forceFill([
                'ban_appeal_reviewed_at' => now(),
                'ban_appeal_reviewed_by_user_id' => $actor->id,
                'ban_appeal_review_note' => $this->clean($note),
            ])->saveOrFail();

            return AppealReview::Upheld;
        });
    }

    /** @param string|null $note For admins only. */
    public function placeLegalHold(User $target, User $actor, ?string $note): void
    {
        LogRetention::withHoldLock(fn () => $target->forceFill([
            'legal_hold_at' => now(),
            'legal_hold_by_user_id' => $actor->id,
            'legal_hold_note' => $this->clean($note),
        ])->saveOrFail());
    }

    /** Lift a hold. Appeals kept only because of it go too. */
    public function releaseLegalHold(User $target): void
    {
        LogRetention::withHoldLock(fn () => $this->locked($target, function () use ($target): void {
            $target->forceFill([
                'legal_hold_at' => null,
                'legal_hold_by_user_id' => null,
                'legal_hold_note' => null,
            ])->saveOrFail();
            $target->heldAppeals()->delete();
        }));
    }

    /** Call under the row lock, before the account's current appeal is cleared or replaced. */
    private function keepIfHeld(User $target): void
    {
        if ($target->ban_appeal_at === null || ! $target->isOnLegalHold()) {
            return;
        }
        $target->heldAppeals()->make()->forceFill([
            'message' => $target->ban_appeal_message,
            'sent_at' => $target->ban_appeal_at,
            'reviewed_at' => $target->ban_appeal_reviewed_at,
            'reviewed_by_user_id' => $target->ban_appeal_reviewed_by_user_id,
            'review_note' => $target->ban_appeal_review_note,
            'kept_at' => now(),
        ])->saveOrFail();
    }

    /**
     * Run $work on the account as it is now, holding its row lock.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function locked(User $user, Closure $work): mixed
    {
        return DB::transaction(static function () use ($user, $work): mixed {
            $current = User::withTrashed()->lockForUpdate()->findOrFail($user->id);
            $user->setRawAttributes($current->getAttributes(), sync: true);
            $user->unsetRelation('restrictions')->unsetRelation('appealReviewedBy')->unsetRelation('heldAppeals');

            return $work();
        });
    }

    private function clean(?string $text): ?string
    {
        $text = $text === null ? null : trim($text);

        return $text === '' ? null : $text;
    }
}
