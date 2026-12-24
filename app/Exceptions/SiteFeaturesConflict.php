<?php

namespace App\Exceptions;

use RuntimeException;

/** The saved site features changed since the caller read them; nothing was written. */
final class SiteFeaturesConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('Site features were changed by someone else. Reload them and try again.'));
    }
}
