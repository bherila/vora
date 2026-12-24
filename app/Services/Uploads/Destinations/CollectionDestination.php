<?php

namespace App\Services\Uploads\Destinations;

use App\Enums\MediaPurpose;
use App\Enums\SiteFeature;
use App\Enums\UploadDestinationKind;
use App\Exceptions\UploadDestinationUnavailable;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Character;
use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\User;
use App\Services\Library\LibraryService;
use App\Services\Media\GalleryPrivacy;
use App\Services\Media\MediaDuplicateService;
use App\Services\Uploads\UploadDestination;
use App\Support\SiteFeatures;
use Illuminate\Validation\ValidationException;

/**
 * The owner's Library, under the library module and their own Library
 * access: one of their collections, or none ("My Library"). Submit adds a
 * reference; the upload itself stays "Only me". A shared collection shows
 * its items to its members, so Submit needs the client's confirmation.
 */
final class CollectionDestination implements UploadDestinationStrategy
{
    public function __construct(
        private readonly MediaDuplicateService $duplicates,
        private readonly GalleryPrivacy $privacy,
        private readonly LibraryService $library,
        private readonly SiteFeatures $features,
    ) {}

    public function kind(): UploadDestinationKind
    {
        return UploadDestinationKind::Collection;
    }

    public function resolve(User $user, ?string $ulid): UploadDestination
    {
        UploadDestinationUnavailable::unless(SiteFeature::Library);
        abort_unless($user->canUseLibrary(), 404, __('Not found.'));

        return new UploadDestination($this, collection: $ulid === null ? null
            : ($user->libraryCollections()->where('ulid', $ulid)->first() ?? abort(404, __('Not found.'))));
    }

    public function ulidRule(): DestinationUlid
    {
        return DestinationUlid::Optional;
    }

    public function allowedFields(): array
    {
        return [];
    }

    public function lockForReserve(User $lockedUser, UploadDestination $destination): void {}

    /** The owner's own uploads in their Library, never an item they saved from someone else. */
    public function findExactDuplicate(User $user, ?string $fileHash, UploadDestination $destination, ?int $excludeId = null): ?Media
    {
        return $this->duplicates->findExactDuplicateInLibrary($user, $fileHash, $excludeId);
    }

    public function exactDuplicateHashes(User $user, array $hashes, UploadDestination $destination, array $excludeIds = []): array
    {
        return $this->duplicates->exactDuplicateHashes($user, $hashes, MediaPurpose::Library, excludeIds: $excludeIds);
    }

    public function duplicateRefusal(): string
    {
        return __('This file is already in :library.', ['library' => $this->features->yourLibrary()]);
    }

    public function postsAsIdentity(): bool
    {
        return false;
    }

    /**
     * The owner's own media may go into their Library: into no collection or
     * an unshared one, or (Library uploads) any collection.
     */
    public function committedRefusal(Media $media, UploadDestination $destination, ?int $characterId, bool $sharedCollection): ?string
    {
        // Called per file; a match arm runs only when chosen, so the name is read only for that refusal.
        return match (true) {
            ! in_array($media->purpose, [MediaPurpose::Gallery, MediaPurpose::Library], true) => __('Only gallery or Library media can be added to a collection here.'),
            $media->purpose === MediaPurpose::Library => null,
            $media->character instanceof Character && ! $media->character->is_linked => __('Media posted as a Separate persona cannot be added to :library.', ['library' => $this->features->yourLibrary()]),
            $media->character_id !== null && ! $media->character instanceof Character => __('This upload cannot be shared.'),
            $sharedCollection => __('Media already shared cannot be added to a shared collection here.'),
            default => null,
        };
    }

    /**
     * Membership writers take the collection's lock too. An invitation made
     * since the upload must require fresh confirmation.
     */
    public function lockForSubmit(User $lockedUser, UploadDestination $destination, SubmitUploadsRequest $request): LockedDestination
    {
        if ($destination->collection === null) {
            return new LockedDestination($destination);
        }
        $collection = $lockedUser->libraryCollections()->lockForUpdate()->findOrFail($destination->collection->id);
        $shared = $collection->members()->exists();
        if ($shared && ! $request->confirmsSharedCollection()) {
            throw ValidationException::withMessages([
                'destination.confirm_shared' => __('This collection is shared. Its members will see these files. Confirm to continue.'),
            ]);
        }

        return new LockedDestination($destination, sharedCollection: $shared);
    }

    public function holds(User $user, Media $media, UploadDestination $destination): bool
    {
        return LibraryItem::query()->where('user_id', $user->id)->where('media_id', $media->id)
            ->when($destination->collection !== null, fn ($items) => $items->whereHas(
                'collections', fn ($collections) => $collections->whereKey($destination->collection?->id),
            ))->exists();
    }

    public function adoptionRefusals(User $user, array $drafts, LockedDestination $target): array
    {
        return [];
    }

    /** Committed media is referenced in the collection. */
    public function planCommitted(Media $media, ?array $edit, SubmitUploadsRequest $request): string
    {
        return 'update';
    }

    /** A reference in the collection; the upload stays "Only me". */
    public function adopt(User $user, SubmitUploadsRequest $request, LockedDestination $target, array $drafts): void
    {
        $this->library->referenceUploads($user, $drafts, $target->destination->collection);
        $this->privacy->submitDrafts($drafts, $request->batch());
    }

    /** Committed media into the Library. */
    public function update(User $user, SubmitUploadsRequest $request, LockedDestination $target, Media $media): string
    {
        $collection = $target->destination->collection;
        $existing = LibraryItem::query()->where('user_id', $user->id)->where('media_id', $media->id)->first();
        if ($existing instanceof LibraryItem && ($collection === null
            || $existing->collections()->whereKey($collection->id)->exists())) {
            return 'unchanged';
        }
        $item = $existing ?? $this->library->referenceMedia($user, $media);
        $this->library->addToCollection($user, $item, $collection?->ulid);

        return 'updated';
    }

    public function afterSubmit(User $user, SubmitUploadsRequest $request, int $adopted): void {}
}
