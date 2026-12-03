<?php

namespace App\Console\Commands;

use App\Models\InviteGrant;
use App\Models\User;
use App\Services\Auth\ProviderInviteRules;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Moves everyone's invites left (active invite_grants) to their allowance at the identity provider,
 * once, when its invite rules are switched on (docs/provider-invites.md). Each person's balance is
 * added to whatever the provider already gives them, until the latest of their grants' expiries
 * (none if any grant never lapses), and their grants here are then spent. A preview unless
 * --apply. People not bound to the provider are listed and keep their balance here.
 */
class MoveInviteBalancesToProvider extends Command
{
    protected $signature = 'vora:move-invite-balances-to-provider
        {--actor= : The id of the administrator (bound to the provider) the provider records as giving them}
        {--apply : Add them at the provider and spend them here}
        {--pace=2 : Seconds between requests, to stay under the provider\'s limit for this application}';

    protected $description = 'Move invite balances to allowances at the identity provider';

    public function handle(ProviderInviteRules $rules): int
    {
        $actor = User::query()->find((int) $this->option('actor'));
        if (! $actor instanceof User || ! $actor->isAdmin() || ProviderInviteRules::subject($actor) === null) {
            $this->components->error('Give --actor: the id of an administrator who has signed in through the provider.');

            return self::FAILURE;
        }

        $grants = InviteGrant::query()->where('remaining', '>', 0)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('user_id')->get()->groupBy('user_id');

        $rows = [];
        $failed = 0;
        $first = true;
        foreach ($grants as $userId => $held) {
            $holder = User::query()->find($userId);
            $balance = (int) $held->sum('remaining');
            $expiresAt = $held->contains(fn (InviteGrant $grant): bool => $grant->expires_at === null) ? null : $held->max('expires_at');
            $outcome = match (true) {
                $holder === null => 'stays: no account',
                ProviderInviteRules::subject($holder) === null => 'stays: not bound to the provider',
                default => 'moves',
            };

            if ($outcome === 'moves' && $this->option('apply')) {
                if (! $first) {
                    usleep((int) (max(0.0, (float) $this->option('pace')) * 1_000_000));
                }
                $first = false;
                try {
                    $allowance = $rules->give($actor, $holder, $balance, $expiresAt === null ? null : Carbon::instance($expiresAt));
                    DB::transaction(fn () => InviteGrant::query()->whereKey($held->modelKeys())->update(['remaining' => 0]));
                    $outcome = "moved: {$allowance->remaining} at the provider";
                } catch (ApplicationInvitationException $refused) {
                    $outcome = "failed: {$refused->error->value}";
                    $failed++;
                }
            }

            $rows[] = [$userId, $balance, $expiresAt?->toDateString() ?? 'never', $outcome];
        }

        $this->table(['Account', 'Invites left', 'Until', 'Outcome'], $rows);
        if (! $this->option('apply')) {
            $this->components->info('Preview only: run again with --apply to move them.');

            return self::SUCCESS;
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
