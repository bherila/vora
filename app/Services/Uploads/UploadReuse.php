<?php

namespace App\Services\Uploads;

use App\Enums\MediaPurpose;
use App\Models\Media;
use App\Models\User;

/**
 * Whether a file the owner already uploaded can be included in Submit instead
 * of being uploaded again (docs/media/upload-draft-review.md, "Reuse of
 * skipped files"). The selection check and Submit both ask here, so a tile
 * shown as "will be added" is one Submit accepts.
 *
 * - The owner's unsubmitted upload is adopted wherever it is sent.
 * - Committed gallery media on the Submit identity may stay as it is, or take
 *   a privacy edit the owner opted into per file.
 * - The owner's own media may go into their Library: into no collection or an
 *   unshared one, or (Library uploads) any collection.
 * - The same event's own media is a no-op there.
 * - Everything else is refused: another identity, into or out of an event,
 *   Separate-persona media into the Library, rejected or deleted uploads.
 *
 * The rules for committed media are each destination strategy's
 * committedRefusal().
 */
class UploadReuse
{
    /** Where the owner's upload is now, for the owner only. */
    public function where(Media $media): string
    {
        return match (true) {
            $media->purpose === MediaPurpose::Event => 'event',
            $media->purpose === MediaPurpose::Library => 'library',
            ! $media->isSubmitted() => 'not_submitted',
            $media->character_id !== null => 'persona',
            default => 'profile',
        };
    }

    /**
     * Null when $media can be included in a Submit to $destination as
     * $characterId (null: the account), otherwise why not.
     */
    public function refusal(User $owner, Media $media, UploadDestination $destination, ?int $characterId, bool $sharedCollection): ?string
    {
        if ($media->user_id !== $owner->id) {
            return __('This upload is not available.');
        }
        if ($media->trashed() || $media->isRejected() || $media->isGalleryHidden() || $media->purpose === MediaPurpose::Chat) {
            return __('This upload cannot be shared.');
        }
        if (! $media->isReady()) {
            return __('This file is still uploading. Submit again when it finishes.');
        }
        if ($media->purpose === MediaPurpose::Gallery && ! $media->isSubmitted()) {
            // An owner may already have assigned an Only me persona by PATCH.
            if ($media->character_id !== null && (! $destination->strategy->postsAsIdentity() || $media->character_id !== $characterId)) {
                return __('Detach the persona before submitting this file elsewhere.');
            }

            return null;
        }

        return $destination->strategy->committedRefusal($media, $destination, $characterId, $sharedCollection);
    }
}
