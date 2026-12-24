<?php

namespace App\Http\Requests\Concerns;

/**
 * For browser confirmations of an agent's proposal: refuse a query string, or
 * any field besides the token and the listed ones, before validating.
 */
trait AcceptsOnlyItsFields
{
    /** @param list<string> $fields */
    protected function refuseOtherInput(array $fields): void
    {
        abort_if($this->query->count() || array_diff(array_keys($this->all()), ['_token', ...$fields]), 422);
    }
}
