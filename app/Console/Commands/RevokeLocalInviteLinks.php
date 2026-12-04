<?php

namespace App\Console\Commands;

use App\Services\InviteService;
use Illuminate\Console\Command;

/**
 * One-off clean-up after local sign-in was removed (docs/auth-modes.md): revokes the invite links
 * that could still have been redeemed and returns each one's invite to the grant it was drawn
 * from, so the holder can spend it on an invitation through the identity provider. A preview
 * unless --apply; running it again changes nothing.
 */
class RevokeLocalInviteLinks extends Command
{
    protected $signature = 'vora:revoke-local-invite-links
        {--apply : Revoke the links and refund their invites}';

    protected $description = 'Revoke unused invite links from local sign-in and refund their invites';

    public function handle(InviteService $invites): int
    {
        $apply = (bool) $this->option('apply');
        $counts = $invites->revokeUnusedLinks($apply);

        $this->table(['Unused links', 'Invites refunded'], [[$counts['revoked'], $counts['refunded']]]);
        if (! $apply) {
            $this->components->info('Preview only: run again with --apply to revoke them and refund their invites.');
        }

        return self::SUCCESS;
    }
}
