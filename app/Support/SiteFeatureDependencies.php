<?php

namespace App\Support;

use App\Enums\SiteFeature;

/**
 * Reads the dependencies between site features ({@see SiteFeature::requires()})
 * for Admin → Features: what the page shows, and the explanation a refused
 * configuration gets. {@see SiteFeatures::save()} enforces the same rule.
 */
class SiteFeatureDependencies
{
    /** @return list<SiteFeature> */
    public function requires(SiteFeature $feature): array
    {
        return $feature->requires();
    }

    /**
     * Each feature that would be on without a feature it needs.
     *
     * @param  array<string, bool>  $features  a complete proposed configuration
     * @return array<string, list<SiteFeature>> by the key of the feature that is on
     */
    public function unmet(array $features): array
    {
        $unmet = [];
        foreach (SiteFeature::cases() as $feature) {
            if (($features[$feature->value] ?? false) !== true) {
                continue;
            }
            $missing = array_values(array_filter(
                $feature->requires($features['events'] ?? false),
                static fn (SiteFeature $required): bool => ($features[$required->value] ?? false) !== true,
            ));
            if ($missing !== []) {
                $unmet[$feature->value] = $missing;
            }
        }

        return $unmet;
    }

    /**
     * A plain explanation that names both ways out and turns nothing on.
     *
     * @param  list<SiteFeature>  $missing
     */
    public static function explain(SiteFeature $feature, array $missing): string
    {
        $names = ['feature' => $feature->label(), 'required' => Locales::list(array_map(static fn (SiteFeature $required): string => $required->label(), $missing))];

        return Locales::sentences(
            __(':feature needs :required.', $names),
            ...array_map(static fn (SiteFeature $required): string => $feature->requirementReason($required), $missing),
            ...[__('Turn on :required as well, or leave :feature off.', $names)],
        );
    }
}
