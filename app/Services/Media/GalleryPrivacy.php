<?php

namespace App\Services\Media;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\Media;

/**
 * The privacy edits a gallery item takes: a persona, whose privacy it then
 * inherits, or an audience of its own. Shared by the single and bulk edit
 * routes and by Submit, so all of them apply the same rules. Callers hold the
 * transaction and write the privacy audit record.
 */
class GalleryPrivacy
{
    /**
     * A persona's allowlist, when its audience is Specific people.
     *
     * @return list<int>
     */
    public function characterAudienceUserIds(Character $character): array
    {
        if ($character->audience !== Audience::SpecificPeople) {
            return [];
        }

        return $character->audienceMembers()->pluck('user_id')->map('intval')->sort()->values()->all();
    }

    /**
     * Post the item as the persona: it inherits the persona's audience,
     * discoverability and allowlist.
     *
     * @param  list<int>|null  $memberIds  the persona's allowlist, when the caller already read it
     */
    public function assignCharacter(Media $media, Character $character, ?array $memberIds = null): void
    {
        $media->character_id = $character->id;
        $media->audience = $character->audience;
        $media->discoverable = $character->discoverable;
        $media->save();
        $media->syncAudienceMembers($memberIds ?? $this->characterAudienceUserIds($character));
    }

    /**
     * Give the item its own audience. The allowlist only applies to Specific
     * people; an empty one means only the owner.
     *
     * @param  list<int>  $memberIds
     */
    public function setPrivacy(Media $media, Audience $audience, bool $discoverable, array $memberIds): void
    {
        $media->audience = $audience;
        $media->discoverable = $discoverable;
        $media->save();
        $media->syncAudienceMembers($audience === Audience::SpecificPeople ? $memberIds : []);
    }

    /** Only the owner (and admins) can see it: Specific people with nobody on the list. */
    public function isOnlyMe(Media $media): bool
    {
        return $media->audience === Audience::SpecificPeople && ! $media->audienceMembers()->exists();
    }

    /**
     * An ordinary edit that lets anyone else see an unsubmitted upload
     * submits it to the profile: it stops reading "Not submitted". It is
     * never announced, because edits never announce (announce stays off).
     * Narrowing it, or editing anything but its privacy, leaves it as it is.
     */
    public function submitIfShared(Media $media): void
    {
        if ($media->isSubmitted() || ! $media->isGalleryMedia() || $this->isOnlyMe($media)) {
            return;
        }
        $media->forceFill(['submitted_at' => $media->freshTimestamp()])->save();
    }
}
