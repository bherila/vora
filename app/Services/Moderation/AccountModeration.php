<?php

namespace App\Services\Moderation;

use App\Models\User;
use App\Services\Chat\ChatState;
use App\Support\LogRetention;

/**
 * Account-level moderation shared by Admin → Users and Admin → Reports, so a
 * ban or legal hold works the same from either page.
 *
 * A ban's reason is shown to the person on their ban notice; a legal hold's
 * note is for admins only.
 */
final class AccountModeration
{
    public function __construct(private readonly ChatState $chatState) {}

    /** @param string|null $reasonShownToPerson Shown on the person's ban notice. */
    public function ban(User $target, User $actor, ?string $reasonShownToPerson, bool $hideContent): void
    {
        $target->forceFill([
            'banned_at' => now(),
            'banned_by_user_id' => $actor->id,
            'ban_reason' => $this->clean($reasonShownToPerson),
            'ban_hides_content' => $hideContent,
        ])->saveOrFail();
        $this->chatState->touchUserAndPeers($target);
    }

    /** Lift a ban. Clears the ban state and any recorded appeal. */
    public function unban(User $target): void
    {
        $target->forceFill([
            'banned_at' => null,
            'banned_by_user_id' => null,
            'ban_reason' => null,
            'ban_hides_content' => false,
            'ban_appeal_message' => null,
            'ban_appeal_at' => null,
        ])->save();
        $this->chatState->touchUserAndPeers($target);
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

    public function releaseLegalHold(User $target): void
    {
        LogRetention::withHoldLock(fn () => $target->forceFill([
            'legal_hold_at' => null,
            'legal_hold_by_user_id' => null,
            'legal_hold_note' => null,
        ])->saveOrFail());
    }

    private function clean(?string $text): ?string
    {
        $text = $text === null ? null : trim($text);

        return $text === '' ? null : $text;
    }
}
