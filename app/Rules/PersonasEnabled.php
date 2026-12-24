<?php

namespace App\Rules;

use App\Support\InstanceFeatures;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses writing as a persona while personas are turned off, so a stale page
 * cannot add content under a persona the site no longer offers. Writing as
 * the account (a null persona) is unaffected. The persona, its content and
 * its separation from its owner are kept for when personas return.
 */
final class PersonasEnabled implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== null && ! InstanceFeatures::enabled('personas')) {
            $fail(__('Personas are turned off on this site.'));
        }
    }
}
