<?php

namespace App\Enums;

/**
 * An uploader's per-item choice about original downloads: follow the Event's
 * setting, or allow or block downloads whatever it says.
 */
enum OriginalDownloadOverride: string
{
    case Inherit = 'inherit';
    case Allow = 'allow';
    case Block = 'block';
}
