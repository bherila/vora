<?php

namespace App\Services\Library;

use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Models\LibraryCollection;
use App\Models\LibraryItem;
use App\Models\User;
use App\Services\Moderation\RestrictionGate;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Library's item listing for one viewer, and the Previous/Next items
 * around one of its items.
 *
 * The listing and the item page's neighbours share {@see self::query()}, so a
 * Previous/Next link only ever leads to an item the viewer's own Library view
 * lists, in the same order (newest first, ties by id).
 */
class LibraryListing
{
    /** The Library views that list items; `media` is the Profile media view. */
    public const SECTIONS = ['all', 'uploaded', 'saved', 'notes', 'shared'];

    private const ULID_PATTERN = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/';

    /** Longer than any `from` the Library page writes. */
    private const MAX_FROM_LENGTH = 200;

    public function __construct(
        private readonly LibraryAccess $access,
        private readonly RestrictionGate $restrictions,
        private readonly LibraryPresenter $presenter,
    ) {}

    /**
     * The items one Library view lists for the viewer: a section, or a
     * collection the caller has already checked the viewer may see.
     *
     * @return Builder<LibraryItem>
     */
    public function query(User $user, string $section, ?LibraryCollection $collection = null, ?string $search = null): Builder
    {
        $query = $section === 'shared' ? $this->access->sharedItems($user) : $user->libraryItems()->getQuery();
        if ($collection instanceof LibraryCollection) {
            $query = $collection->items()->getQuery();
        }
        if ($section === 'uploaded') {
            $query->where('source', 'upload');
        } elseif ($section === 'saved') {
            $query->where('source', 'saved');
        } elseif ($section === 'notes') {
            $query->whereNull('media_id');
        }
        if ($search !== null && $search !== '') {
            $query->where(fn (Builder $q) => $q->where('title', 'like', '%'.$search.'%')->orWhere('body', 'like', '%'.$search.'%'));
        }
        $query->where(fn (Builder $visible) => $visible->where('library_items.user_id', $user->id)->orWhere('source', '!=', 'saved'));
        $restricted = $this->restrictions->denies($user, RestrictionCapability::MediaView);
        $query->where(function (Builder $q) use ($user, $restricted): void {
            $q->where('library_items.user_id', $user->id)->orWhereNull('media_id')
                ->orWhereHas('media', function (Builder $media) use ($user, $restricted): void {
                    $media->where(function (Builder $acl) use ($user): void {
                        $acl->where('purpose', '!=', MediaPurpose::Event->value)
                            ->orWhere(fn (Builder $eventMedia) => $eventMedia->where('purpose', MediaPurpose::Event->value)->viewableBy($user));
                    })->where('upload_status', 'ready')->where(function (Builder $visible) use ($user, $restricted): void {
                        $visible->where('user_id', $user->id);
                        if (! $restricted) {
                            $visible->orWhere('moderation_status', 'approved');
                        }
                    });
                });
        });

        return $query;
    }

    /**
     * Previous/Next around an item the viewer may open, within the Library
     * view named by the item page's `from` (the path its "Back" link returns
     * to). Without `from`, the default view: All for the viewer's own item,
     * Shared with me for someone else's. An unreadable `from`, a collection
     * the viewer cannot see, or a view that does not list the item gives no
     * links, so nothing is said about why.
     *
     * @return array{previous: ?array<string, mixed>, next: ?array<string, mixed>}|null
     */
    public function neighbours(LibraryItem $item, User $user, mixed $from): ?array
    {
        $context = $this->context($item, $user, $from);
        $createdAt = $item->created_at;
        if ($context === null || $createdAt === null) {
            return null;
        }
        [$section, $collection, $returnPath] = $context;
        $listing = fn (): Builder => $this->query($user, $section, $collection);
        if (! $listing()->whereKey($item->id)->exists()) {
            return null;
        }

        $newer = $listing()
            ->where(fn (Builder $seek) => $seek->where('library_items.created_at', '>', $createdAt)
                ->orWhere(fn (Builder $tie) => $tie->where('library_items.created_at', $createdAt)->where('library_items.id', '>', $item->id)))
            ->orderBy('library_items.created_at')->orderBy('library_items.id')
            ->select('library_items.*')->with('media')->first();
        $older = $listing()
            ->where(fn (Builder $seek) => $seek->where('library_items.created_at', '<', $createdAt)
                ->orWhere(fn (Builder $tie) => $tie->where('library_items.created_at', $createdAt)->where('library_items.id', '<', $item->id)))
            ->orderByDesc('library_items.created_at')->orderByDesc('library_items.id')
            ->select('library_items.*')->with('media')->first();

        return [
            'previous' => $newer instanceof LibraryItem ? $this->presenter->neighbour($newer, $user, $returnPath) : null,
            'next' => $older instanceof LibraryItem ? $this->presenter->neighbour($older, $user, $returnPath) : null,
        ];
    }

    /**
     * The section, collection and canonical return path named by `from`, or
     * null when it names no Library view this viewer can list. Only the path
     * `/library` with an optional `section` or `collection` is read; the
     * return path is rebuilt from those, never echoed.
     *
     * @return array{0: string, 1: ?LibraryCollection, 2: string}|null
     */
    private function context(LibraryItem $item, User $user, mixed $from): ?array
    {
        if ($from === null || $from === '') {
            $section = $item->user_id === $user->id ? 'all' : 'shared';

            return [$section, null, $section === 'all' ? '/library' : '/library?section=shared'];
        }
        if (! is_string($from) || strlen($from) > self::MAX_FROM_LENGTH) {
            return null;
        }
        $url = parse_url($from);
        if ($url === false || ($url['path'] ?? null) !== '/library' || isset($url['scheme']) || isset($url['host'])) {
            return null;
        }
        parse_str($url['query'] ?? '', $query);
        $collectionUlid = $query['collection'] ?? null;
        if ($collectionUlid !== null && $collectionUlid !== '') {
            if (! is_string($collectionUlid) || preg_match(self::ULID_PATTERN, $collectionUlid) !== 1) {
                return null;
            }
            $collection = LibraryCollection::query()->where('ulid', $collectionUlid)->with(['owner', 'members'])->first();
            if (! $collection instanceof LibraryCollection || ! $this->access->canViewCollection($user, $collection)) {
                return null;
            }

            return ['all', $collection, '/library?collection='.$collection->ulid];
        }
        $section = $query['section'] ?? 'all';
        if (! is_string($section) || ! in_array($section, self::SECTIONS, true)) {
            return null;
        }

        return [$section, null, $section === 'all' ? '/library' : '/library?section='.$section];
    }
}
