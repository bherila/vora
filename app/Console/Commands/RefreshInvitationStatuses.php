<?php

namespace App\Console\Commands;

use App\Services\Auth\InviteLinkService;
use App\Services\Auth\ProviderInvitationService;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use Illuminate\Console\Command;

/**
 * Asks the identity provider how this installation's pending invitations stand, so the Invites
 * page shows the ones people accepted as accepted rather than expired.
 */
class RefreshInvitationStatuses extends Command
{
    protected $signature = 'vora:refresh-invitation-statuses {--limit=100 : The most invitations to ask about in one run}';

    protected $description = 'Record which pending provider invitations were accepted or revoked';

    public function handle(ProviderInvitationService $invitations, InviteLinkService $links): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        try {
            ['checked' => $checked, 'changed' => $changed] = $invitations->refreshStatuses($limit);
            ['checked' => $inviters, 'changed' => $changedLinks] = $links->refresh($limit);
        } catch (ApplicationInvitationException $failure) {
            // The reason only: never an address.
            $this->components->error("The provider did not answer ({$failure->error->value}).");

            return self::FAILURE;
        }

        $this->components->info("Asked about {$checked} invitation(s); {$changed} no longer pending.");
        $this->components->info("Asked about the links of {$inviters} person(s); {$changedLinks} no longer active.");

        return self::SUCCESS;
    }
}
