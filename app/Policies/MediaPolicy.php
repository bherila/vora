<?php

namespace App\Policies;

use App\Enums\MediaPurpose;
use App\Models\Character;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventMediaQueries;

class MediaPolicy
{
    /**
     * Admins may do anything with any media (including review).
     */
    public function before(User $user, string $ability, ?Media $media = null): ?bool
    {
        if ($media?->purpose === MediaPurpose::Chat) {
            return $ability === 'complete' && $media->user_id === $user->id;
        }

        return $user->isAdmin() ? true : null;
    }

    /**
     * Viewing honours the media's visibility. The owner (and admins, via
     * before()) may always view their own media regardless of review state;
     * everyone else may only see content that has passed admin review, so a
     * pending or rejected item is never exposed to other users.
     */
    public function view(User $user, Media $media): bool
    {
        // Without profiles, gallery media is its owner's alone ("Your media").
        if ($media->trashed() || $media->hiddenByInstanceFrom($user)) {
            return false;
        }

        if ($media->purpose === MediaPurpose::Event && ($user->trashed() || ! $user->isActive() || ! $user->isApproved())) {
            return false;
        }
        if ($media->user_id === $user->id) {
            return true;
        }
        if ($media->purpose === MediaPurpose::Event && (! $media->isReady()
            || ! app(EventAccess::class)->canView($user, $media->event))) {
            return false;
        }

        // Media owned by a deleted, deactivated, or disabled account is hidden
        // from other users on every path (direct ULID/HLS links included).
        // Admins bypass this via before(). Mirrors StoryPolicy::view.
        $owner = $media->purpose === MediaPurpose::Event && $media->relationLoaded('user') ? $media->user : null;
        if ($owner === null || array_diff(
            ['approved_at', 'deleted_at', 'deactivated_at', 'is_disabled', 'banned_at', 'ban_hides_content'],
            array_keys($owner->getAttributes()),
        ) !== []) {
            $owner = User::withTrashed()->find($media->user_id);
        }
        if ($owner === null || $owner->trashed() || ! $owner->isActive()
            || ($media->purpose === MediaPurpose::Event && ! $owner->isApproved())) {
            return false;
        }

        // Soft-deleting a persona deliberately retains media.character_id for
        // restore. The default relation then resolves to null; treating that as
        // account-authored media would expose the human uploader on a URL that
        // visitors learned through the Separate persona. Keep it owner/admin-only
        // until the persona is restored.
        if ($media->character_id !== null && ! $media->character instanceof Character) {
            return false;
        }

        return $media->isApprovedContent() && $media->isViewableBy($user);
    }

    /**
     * Playing the review copy of an upload that waits in an Event this person
     * hosts (admins pass through before()). It grants nothing else: saving,
     * sharing and favorites all ask for view(), which a pending upload fails.
     */
    public function review(User $user, Media $media): bool
    {
        return app(EventMediaQueries::class)->canReview($user, $media);
    }

    /**
     * Numeric-id lookups are an owner/admin management surface. Public sharing
     * must use the unguessable ULID route so sequential ids cannot enumerate
     * other users' media.
     */
    public function viewById(User $user, Media $media): bool
    {
        if ($media->trashed() || $media->hiddenByInstanceFrom($user)) {
            return false;
        }

        return $media->user_id === $user->id;
    }

    public function complete(User $user, Media $media): bool
    {
        if ($media->trashed()) {
            return false;
        }

        return $media->user_id === $user->id;
    }

    public function delete(User $user, Media $media): bool
    {
        if ($media->trashed()) {
            return false;
        }

        return $media->user_id === $user->id;
    }

    public function update(User $user, Media $media): bool
    {
        if ($media->trashed()) {
            return false;
        }

        return $media->user_id === $user->id;
    }

    /**
     * Chapters are the uploader's curation of their own video: an authorship
     * relationship, not a role (admins pass through before()).
     */
    public function editChapters(User $user, Media $media): bool
    {
        if ($media->trashed() || ! $media->type->isVideo()) {
            return false;
        }

        return $media->user_id === $user->id;
    }
}
