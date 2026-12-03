<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\ProviderInviteRules;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Adds invitations to one person's allowance at the identity provider, for "issue to everyone"
 * under the provider's invite rules (docs/provider-invites.md). One job per person, spaced out
 * when dispatched, because the provider answers each application a limited number of times a
 * minute. A refusal for the rate is retried; anything else is logged and dropped.
 */
class IssueProviderInviteAllowance implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public readonly int $holderId,
        public readonly int $adminId,
        public readonly int $quantity,
        public readonly ?string $expiresAt,
    ) {}

    public function handle(ProviderInviteRules $rules): void
    {
        $holder = User::query()->find($this->holderId);
        $admin = User::query()->find($this->adminId);
        if (! ProviderInviteRules::enabled() || $holder === null || $admin === null || ! $admin->isAdmin() || ! $holder->can_receive_invites) {
            return;
        }

        try {
            $rules->give($admin, $holder, $this->quantity, $this->expiresAt === null ? null : Carbon::parse($this->expiresAt));
        } catch (ApplicationInvitationRateLimited $limited) {
            $this->release($limited->retryAfter ?? 60);
        } catch (ApplicationInvitationException|InvalidArgumentException $failed) {
            Log::warning('Invitations could not be added to a person\'s allowance at the provider.', [
                'user_id' => $this->holderId,
                'error' => $failed instanceof ApplicationInvitationException ? $failed->error->value : 'not_bound',
            ]);
        }
    }
}
