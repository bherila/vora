<?php

namespace App\Notifications\Concerns;

use App\Enums\SiteFeature;
use App\Support\InstanceFeatures;
use App\Support\NotificationFeatures;

/**
 * A notification about a feature that can be turned off. via() returns no
 * channels while it is off, so nothing is queued, and shouldSend() checks
 * again when a queued notification is finally delivered, in case the feature
 * was turned off meanwhile.
 */
trait RequiresSiteFeatures
{
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->siteFeaturesOn();
    }

    protected function siteFeaturesOn(): bool
    {
        foreach ($this->requiredSiteFeatures() as $feature) {
            if (! InstanceFeatures::enabled($feature)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<SiteFeature> */
    protected function requiredSiteFeatures(): array
    {
        return NotificationFeatures::REQUIRES[static::class] ?? [];
    }
}
