<?php

namespace App\Console\Commands;

use App\Services\Auth\InviteLineage;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use Illuminate\Console\Command;

/**
 * Follows the identity provider's admissions onward from the last read and links each account to
 * whoever invited it (docs/provider-invites.md). Does nothing unless the provider's invite rules
 * are on.
 */
class SyncInviteLineage extends Command
{
    protected $signature = 'vora:sync-invite-lineage {--from-start : Read the feed from its beginning}';

    protected $description = "Link accounts to their inviters from the identity provider's admissions";

    public function handle(InviteLineage $lineage): int
    {
        if (! InviteLineage::enabled()) {
            $this->components->info('The provider\'s invite rules are off (VORA_PROVIDER_INVITE_RULES).');

            return self::SUCCESS;
        }
        if ($this->option('from-start')) {
            cache()->forget(InviteLineage::CURSOR_KEY);
        }

        try {
            $read = $lineage->syncFeed();
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            $this->components->error("The provider's admissions could not be read ({$unavailable->reason}).");

            return self::FAILURE;
        }

        $this->components->info("Read {$read} admission(s).");

        return self::SUCCESS;
    }
}
