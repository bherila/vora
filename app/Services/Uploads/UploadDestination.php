<?php

namespace App\Services\Uploads;

use App\Enums\UploadDestinationKind;
use App\Models\Event;
use App\Models\LibraryCollection;
use App\Models\UploadBatch;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Support\InstanceFeatures;

/**
 * Where an upload goes on Submit: the owner's profile, an event they can see,
 * or their Library, either one of their own collections or no collection. Resolved per request for the
 * caller, so a destination they cannot use answers 404 like a missing one.
 */
final readonly class UploadDestination
{
    private function __construct(
        public UploadDestinationKind $kind,
        public ?Event $event = null,
        public ?LibraryCollection $collection = null,
    ) {}

    /** The caller's destination, or 404 when it is missing or not theirs to use. */
    public static function resolve(User $user, UploadDestinationKind $kind, ?string $ulid): self
    {
        return match ($kind) {
            UploadDestinationKind::Profile => InstanceFeatures::enabled('profiles') ? new self($kind) : abort(404, 'Not found.'),
            UploadDestinationKind::Event => new self($kind, event: ($ulid === null ? null
                : app(EventAccess::class)->visibleTo(Event::query(), $user)->where('ulid', $ulid)->first()) ?? abort(404, 'Not found.')),
            // No collection: the owner's Library itself ("My Library").
            UploadDestinationKind::Collection => ! $user->canUseLibrary() ? abort(404, 'Not found.')
                : new self($kind, collection: $ulid === null ? null
                    : ($user->libraryCollections()->where('ulid', $ulid)->first() ?? abort(404, 'Not found.'))),
        };
    }

    public function ulid(): ?string
    {
        return $this->event?->ulid ?? $this->collection?->ulid;
    }

    /** A collection shared with anyone widens what its items' viewers can see. */
    public function isSharedCollection(): bool
    {
        return $this->collection instanceof LibraryCollection && $this->collection->members()->exists();
    }

    /** @return array{destination_kind: UploadDestinationKind, event_id: ?int, library_collection_id: ?int} */
    public function batchAttributes(): array
    {
        return ['destination_kind' => $this->kind, 'event_id' => $this->event?->id, 'library_collection_id' => $this->collection?->id];
    }

    public function isBatchDestination(UploadBatch $batch): bool
    {
        return $batch->destination_kind === $this->kind
            && $batch->event_id === $this->event?->id
            && $batch->library_collection_id === $this->collection?->id;
    }

    /** @return array{kind: string, ulid: ?string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'ulid' => $this->ulid()];
    }
}
