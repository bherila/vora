<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Deployment identity: release scripts check that the server's APP_PROFILE is
 * the target they mean to deploy. The profile only seeds defaults for an
 * installation that has saved no site features; `ops:site-features` reports
 * what is in effect.
 */
final class InstanceProfileCommand extends Command
{
    protected $signature = 'ops:instance-profile {--expect= : Fail if the configured deployment profile differs}';

    protected $description = 'Report the deployment profile without exposing credentials';

    public function handle(): int
    {
        $profile = config('instance.profile');
        if ($this->option('expect') !== null && $profile !== $this->option('expect')) {
            $this->error('Configured instance profile does not match the deployment target.');

            return self::FAILURE;
        }

        $this->line(json_encode(['profile' => $profile], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
