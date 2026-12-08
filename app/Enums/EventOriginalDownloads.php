<?php

namespace App\Enums;

/**
 * Who may download an Event item's original file by default. An uploader can
 * override it per item (OriginalDownloadOverride); the uploader and admins
 * (the Event organizers) can always download.
 */
enum EventOriginalDownloads: string
{
    case Everyone = 'everyone';
    case OwnersAndOrganizers = 'owners_and_organizers';
}
