<?php

namespace App\Services\Media;

use App\Enums\Audience;
use App\Events\ContentPrivacySynced;
use App\Models\AudienceMember;
use App\Models\Character;
use App\Models\Media;
use Illuminate\Support\Facades\DB;

/**
 * The privacy edits a gallery item takes: a persona, whose privacy it then
 * inherits, or an audience of its own. Shared by the single and bulk edit
 * routes and by Submit, so all of them apply the same rules. Callers hold the
 * transaction and write the privacy audit record.
 */
class GalleryPrivacy
{
    /**
     * Apply the fields shared by a locked set of gallery drafts. No storage
     * key changes here. Keep model observers for existing posts and verified
     * version groups. Submit synchronizes announcements after membership.
     *
     * @param  list<Media>  $drafts
     * @param  array<string,mixed>  $privacy
     */
    public function submitDrafts(array $drafts, string $batch, array $privacy = []): void
    {
        $attributes = ['upload_batch' => $batch, 'submitted_at' => now()] + $privacy;
        $plain = [];
        foreach ($drafts as $media) {
            $media->forceFill($attributes);
            if ($media->canonical_post_id !== null || $media->announcement_post_id !== null || $media->version_sha256 !== null
                || ($privacy === [] && $media->announce_on_approval)) {
                $media->save();
            } else {
                $plain[] = $media->id;
                $media->syncOriginalAttributes(array_keys($attributes));
            }
        }
        if ($plain !== []) {
            Media::query()->whereKey($plain)->update($attributes);
        }
    }

    /**
     * All drafts in a Submit get the same allowlist. Flush changes before
     * synchronizing the announcements and recording each policy.
     *
     * @param  list<Media>  $drafts
     * @param  list<int>  $members
     */
    public function replaceMembers(array $drafts, array $members): void
    {
        $morph = (new Media)->getMorphClass();
        AudienceMember::query()->where('privacyable_type', $morph)
            ->whereIn('privacyable_id', array_column($drafts, 'id'))->delete();
        $rows = [];
        foreach ($drafts as $media) {
            foreach ($members as $id) {
                $rows[] = ['privacyable_type' => $morph, 'privacyable_id' => $media->id, 'user_id' => $id];
                if (count($rows) === 150) {
                    AudienceMember::query()->fillAndInsert($rows);
                    $rows = [];
                }
            }
        }
        if ($rows !== []) {
            AudienceMember::query()->fillAndInsert($rows);
        }
        foreach ($drafts as $media) {
            ContentPrivacySynced::dispatch($media);
        }
    }

    /**
     * @param  list<Media>  $drafts
     * @param  list<int>  $ids
     */
    public function replaceInterests(array $drafts, array $ids): void
    {
        DB::table('media_interests')->whereIn('media_id', array_column($drafts, 'id'))->delete();
        $tags = [];
        $now = now();
        foreach ($drafts as $media) {
            foreach (array_unique($ids) as $id) {
                $tags[] = ['media_id' => $media->id, 'interest_id' => $id, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($tags, 200) as $chunk) {
            DB::table('media_interests')->insert($chunk);
        }
    }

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
