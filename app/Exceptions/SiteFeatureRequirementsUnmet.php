<?php

namespace App\Exceptions;

use App\Support\SiteFeatures;
use InvalidArgumentException;

/**
 * A proposed site configuration turns a feature on without a feature it
 * needs. Nothing was written, and nothing is turned on to make it fit: the
 * admin chooses one of the two resolutions each conflict names.
 *
 * @phpstan-import-type Conflict from SiteFeatures
 */
final class SiteFeatureRequirementsUnmet extends InvalidArgumentException
{
    /** @param  non-empty-list<Conflict>  $conflicts */
    public function __construct(public readonly array $conflicts)
    {
        parent::__construct(implode(' ', array_column($conflicts, 'message')));
    }
}
