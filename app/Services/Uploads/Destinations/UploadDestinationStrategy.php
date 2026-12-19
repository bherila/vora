<?php

namespace App\Services\Uploads\Destinations;

use App\Enums\UploadDestinationKind;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Media;
use App\Models\User;
use App\Services\Uploads\UploadDestination;

/**
 * Everything one kind of upload destination decides for POST /api/uploads,
 * POST /api/uploads/duplicates and Submit (docs/media/upload-draft-review.md):
 * who may use it and under which module, which destination-specific request
 * fields it takes, its exact-duplicate scope, and its part of Submit. One
 * implementation per UploadDestinationKind, chosen by UploadDestinations::for().
 */
interface UploadDestinationStrategy
{
    public function kind(): UploadDestinationKind;

    /**
     * Authorization and module gate: the caller's destination, or 404 when it
     * is missing, not theirs to use, or its module is off.
     */
    public function resolve(User $user, ?string $ulid): UploadDestination;

    /** Whether `destination.ulid` is required, prohibited or optional for this kind. */
    public function ulidRule(): DestinationUlid;

    /**
     * The fields of UploadDestinations::KIND_FIELDS this destination takes.
     * Every other one is refused when sent for it.
     *
     * @return list<string>
     */
    public function allowedFields(): array;

    /**
     * Inside reservation's transaction, after the account lock: re-check the
     * destination's ACL under its own lock, as Submit will (404 when it fails).
     */
    public function lockForReserve(User $lockedUser, UploadDestination $destination): void;

    /** The owner's byte-identical upload already in this destination, if any. */
    public function findExactDuplicate(User $user, ?string $fileHash, UploadDestination $destination, ?int $excludeId = null): ?Media;

    /**
     * Which of $hashes the owner already has in this destination; agrees with
     * findExactDuplicate().
     *
     * @param  list<string>  $hashes
     * @param  list<int>  $excludeIds
     * @return list<string>
     */
    public function exactDuplicateHashes(User $user, array $hashes, UploadDestination $destination, array $excludeIds = []): array;

    /** Why Submit refuses a file whose bytes are already in this destination. */
    public function duplicateRefusal(): string;

    /**
     * Whether Submit here posts as an identity (the account or one persona).
     * An unsubmitted upload already on a persona may only go to such a
     * destination, as that persona.
     */
    public function postsAsIdentity(): bool;

    /**
     * Null when the owner's committed (already shared) $media can be included
     * in a Submit here, otherwise why not (docs/media/upload-draft-review.md,
     * "Reuse of skipped files").
     */
    public function committedRefusal(Media $media, UploadDestination $destination, ?int $characterId, bool $sharedCollection): ?string;

    /**
     * Submit's locks, inside its transaction after the account lock: the
     * destination's ACL, its membership, or the persona it posts as.
     */
    public function lockForSubmit(User $lockedUser, UploadDestination $destination, SubmitUploadsRequest $request): LockedDestination;

    /** Whether $media is already in this destination (a retried Submit's file). */
    public function holds(User $user, Media $media, UploadDestination $destination): bool;

    /**
     * Why an unsubmitted upload cannot become this destination's media, beyond
     * an exact duplicate (which Submit checks for every destination). $target
     * is what Submit's locks read, such as the Event and its capture-time rule.
     *
     * @param  list<Media>  $drafts
     * @return array<int,string> keyed by media id
     */
    public function adoptionRefusals(User $user, array $drafts, LockedDestination $target): array;

    /**
     * What Submit does with committed media: `unchanged`, `update` (then
     * update() runs) or `conflict` (the compare-and-set privacy edit failed).
     *
     * @param  array{audience: string, discoverable: bool, member_ids: list<int>}|null  $edit
     */
    public function planCommitted(Media $media, ?array $edit, SubmitUploadsRequest $request): string;

    /** @param list<Media> $drafts Checked uploads in Submit order. */
    public function adopt(User $user, SubmitUploadsRequest $request, LockedDestination $target, array $drafts): void;

    /** Apply an `update` planned for committed media; returns the file's status. */
    public function update(User $user, SubmitUploadsRequest $request, LockedDestination $target, Media $media): string;

    /** After every file of one Submit call is applied; $adopted counts the adopted uploads. */
    public function afterSubmit(User $user, SubmitUploadsRequest $request, int $adopted): void;
}
