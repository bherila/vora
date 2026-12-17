<?php

namespace App\Services\Uploads;

use App\Enums\MediaPurpose;
use App\Enums\UploadDestinationKind;
use App\Models\Character;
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
            return 'This upload is not available.';
        }
        if ($media->trashed() || $media->isRejected()) {
            return 'This upload cannot be shared.';
        }
        if (! $media->isReady()) {
            return 'This file is still uploading. Submit again when it finishes.';
        }
        if ($media->purpose === MediaPurpose::Gallery && ! $media->isSubmitted()) {
            // An owner may already have assigned an Only me persona by PATCH.
            if ($media->character_id !== null && ($destination->kind !== UploadDestinationKind::Profile || $media->character_id !== $characterId)) {
                return 'Detach the persona before submitting this file elsewhere.';
            }

            return null;
        }

        return match ($destination->kind) {
            UploadDestinationKind::Event => $media->purpose === MediaPurpose::Event && $media->event_id === $destination->event?->id
                ? null : 'Media shared elsewhere cannot be moved into an event.',
            UploadDestinationKind::Profile => match (true) {
                $media->purpose !== MediaPurpose::Gallery => 'Only media already on your profile can be included here.',
                $media->character_id !== $characterId => 'This file is posted as another identity.',
                default => null,
            },
            UploadDestinationKind::Collection => match (true) {
                ! in_array($media->purpose, [MediaPurpose::Gallery, MediaPurpose::Library], true) => 'Only gallery or Library media can be added to a collection here.',
                $media->purpose === MediaPurpose::Library => null,
                $media->character instanceof Character && ! $media->character->is_linked => 'Media posted as a Separate persona cannot be added to your Library.',
                $media->character_id !== null && ! $media->character instanceof Character => 'This upload cannot be shared.',
                $sharedCollection => 'Media already shared cannot be added to a shared collection here.',
                default => null,
            },
        };
    }
}
