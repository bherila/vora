<?php

namespace App\Services\Uploads\Destinations;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\UploadDestinationKind;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Character;
use App\Models\Media;
use App\Models\PrivacyAuditLog;
use App\Models\User;
use App\Services\Media\GalleryPrivacy;
use App\Services\Media\MediaDuplicateService;
use App\Services\Privacy\PrivacyAuditor;
use App\Services\Uploads\UploadDestination;
use App\Support\InstanceFeatures;

/**
 * The owner's profile (gallery), under the profiles module. Submit posts as
 * the account or one persona with the privacy chosen for it, and may change
 * the privacy of media already there when the owner opted in per file.
 */
final class ProfileDestination implements UploadDestinationStrategy
{
    public function __construct(
        private readonly MediaDuplicateService $duplicates,
        private readonly GalleryPrivacy $privacy,
        private readonly PrivacyAuditor $auditor,
    ) {}

    public function kind(): UploadDestinationKind
    {
        return UploadDestinationKind::Profile;
    }

    public function resolve(User $user, ?string $ulid): UploadDestination
    {
        abort_unless(InstanceFeatures::enabled('profiles'), 404, 'Not found.');

        return new UploadDestination($this);
    }

    public function ulidRule(): DestinationUlid
    {
        return DestinationUlid::Prohibited;
    }

    public function allowedFields(): array
    {
        return UploadDestinations::KIND_FIELDS;
    }

    public function lockForReserve(User $lockedUser, UploadDestination $destination): void {}

    /** Every one of the owner's ready uploads counts, including those on personas. */
    public function findExactDuplicate(User $user, ?string $fileHash, UploadDestination $destination, ?int $excludeId = null): ?Media
    {
        return $this->duplicates->findExactDuplicate($user, $fileHash, $excludeId);
    }

    public function exactDuplicateHashes(User $user, array $hashes, UploadDestination $destination): array
    {
        return $this->duplicates->exactDuplicateHashes($user, $hashes, MediaPurpose::Gallery);
    }

    public function duplicateRefusal(): string
    {
        return 'You have already uploaded this file.';
    }

    public function postsAsIdentity(): bool
    {
        return true;
    }

    public function committedRefusal(Media $media, UploadDestination $destination, ?int $characterId, bool $sharedCollection): ?string
    {
        return match (true) {
            $media->purpose !== MediaPurpose::Gallery => 'Only media already on your profile can be included here.',
            $media->character_id !== $characterId => 'This file is posted as another identity.',
            default => null,
        };
    }

    public function lockForSubmit(User $lockedUser, UploadDestination $destination, SubmitUploadsRequest $request): LockedDestination
    {
        $character = $request->character();

        return new LockedDestination(
            $destination,
            character: $character,
            characterMembers: $character instanceof Character ? $this->privacy->characterAudienceUserIds($character) : [],
        );
    }

    public function holds(User $user, Media $media, UploadDestination $destination): bool
    {
        return $media->purpose === MediaPurpose::Gallery;
    }

    public function adoptionRefusal(User $user, Media $media): ?string
    {
        return null;
    }

    /** Committed media is left as it is unless the owner opted in to an edit. */
    public function planCommitted(Media $media, ?array $edit, SubmitUploadsRequest $request): string
    {
        if ($edit === null) {
            return 'unchanged';
        }
        $current = $media->privacySnapshot();

        return $current !== $edit && $current !== $this->targetSnapshot($request) ? 'conflict' : 'update';
    }

    /**
     * Through the same rules as an edit. Announce and the batch are set last,
     * after the audience members, because saving is what announces an
     * approved item (ContentAnnouncementObserver).
     */
    public function adopt(User $user, SubmitUploadsRequest $request, LockedDestination $target, Media $media): string
    {
        $before = $media->privacySnapshot();
        if ($target->character instanceof Character) {
            $this->privacy->assignCharacter($media, $target->character, $target->characterMembers);
        } else {
            $this->privacy->setPrivacy($media, $request->audience(), $request->discoverable(), $request->audienceUserIds());
        }
        $media->interests()->sync($request->interestIds());
        $media->forceFill([
            'upload_batch' => $request->batch(),
            'announce_on_approval' => $request->announce(),
            'submitted_at' => $media->freshTimestamp(),
        ])->save();
        $this->auditor->record($media, $user, $before, $media->privacySnapshot(), $request, PrivacyAuditLog::ACTION_SUBMITTED);
        // Near-duplicates compare within the owner's gallery, now that it is there.
        $this->duplicates->flagPerceptualDuplicate($media);

        return 'submitted';
    }

    /** The opted-in privacy edit of media already on the profile; never announced. */
    public function update(User $user, SubmitUploadsRequest $request, LockedDestination $target, Media $media): string
    {
        $before = $media->privacySnapshot();
        $this->privacy->setPrivacy($media, $request->audience(), $request->discoverable(), $request->audienceUserIds());
        $after = $media->privacySnapshot();
        $this->auditor->record($media, $user, $before, $after, $request);

        return $before === $after ? 'unchanged' : 'updated';
    }

    /** Remember the selection so the next upload can pre-fill it. */
    public function afterSubmit(User $user, SubmitUploadsRequest $request, int $adopted): void
    {
        if ($adopted > 0) {
            $user->last_media_interest_ids = $request->interestIds();
            $user->save();
        }
    }

    /** @return array{audience: string, discoverable: bool, member_ids: list<int>} */
    private function targetSnapshot(SubmitUploadsRequest $request): array
    {
        $audience = $request->audience();
        $members = $audience === Audience::SpecificPeople ? $request->audienceUserIds() : [];
        sort($members);

        return ['audience' => $audience->value, 'discoverable' => $request->discoverable(), 'member_ids' => array_values($members)];
    }
}
