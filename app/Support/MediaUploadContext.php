<?php

namespace App\Support;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\User;

/**
 * What the profile media uploader needs to know about its owner: the personas
 * an upload can belong to (with the privacy each one passes on) and the
 * interests pre-filled from the owner's last upload. Hydrated into /upload, the
 * uploader, and /me, whose bulk edit offers the same personas.
 */
final class MediaUploadContext
{
    /**
     * @return array{characters: list<array{id: int, display_name: string, audience: string, audience_user_ids: list<int>}>, last_interest_ids: list<int>}
     */
    public static function forUser(User $user): array
    {
        $characters = $user->characters()
            ->with('audienceMembers')
            ->orderBy('display_name')
            ->get()
            ->map(fn (Character $character): array => [
                'id' => (int) $character->id,
                'display_name' => (string) $character->display_name,
                'audience' => $character->audience->value,
                'audience_user_ids' => $character->audience === Audience::SpecificPeople
                    ? $character->audienceMembers->pluck('user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all()
                    : [],
            ])
            ->values()
            ->all();

        return [
            'characters' => $characters,
            'last_interest_ids' => array_values(array_map('intval', $user->last_media_interest_ids ?? [])),
        ];
    }
}
