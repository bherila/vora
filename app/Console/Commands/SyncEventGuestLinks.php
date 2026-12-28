<?php

namespace App\Console\Commands;

use App\Services\Events\GuestLinks;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use Illuminate\Console\Command;

/**
 * Adds people who used an Event's guest link to its guest list when their sign-in could not: the
 * provider did not answer then, or their account was not ready (docs/event-instances.md, "Guest links").
 */
class SyncEventGuestLinks extends Command
{
    protected $signature = 'events:sync-guest-links {--from-start : Read the record of uses from its beginning}';

    protected $description = 'Add people who used an Event guest link to its guest list';

    public function handle(GuestLinks $links): int
    {
        if ($this->option('from-start')) {
            cache()->forget(GuestLinks::CURSOR_KEY);
        }
        try {
            $read = $links->sync();
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            $this->components->error("The provider's record of guest link uses could not be read ({$unavailable->reason}).");

            return self::FAILURE;
        }
        $this->components->info("Read {$read} use(s).");

        return self::SUCCESS;
    }
}
