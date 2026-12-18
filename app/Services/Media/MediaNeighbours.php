<?php

namespace App\Services\Media;

use App\Models\Character;
use App\Models\Media;
use App\Models\User;
use App\Services\Privacy\ProfileGate;
use App\Services\Profile\ProfileContentQueries;
use App\Support\MediaFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The items before and after a gallery item for the single media page's
 * Previous/Next links.
 *
 * The order context is the owning identity's gallery as the viewer's profile
 * tab lists it: the account's own media on its profile, or a persona's media
 * on its /c/{ulid} page, newest first. Neighbours come from the very builder
 * that tab uses ({@see ProfileContentQueries::media()}), behind the same gate
 * as the tab, so a link never leads to an item the viewer's own listing would
 * hide, and nothing is said about items it hides. Where the viewer may not list
 * that gallery, or the item is not in it, there is no context and no links.
 *
 * Opened from Explore, the order context is instead the Explore view the grid
 * was showing ({@see self::inExplore()}).
 */
class MediaNeighbours
{
    public function __construct(
        private readonly ProfileContentQueries $queries,
        private readonly ProfileGate $profiles,
        private readonly MediaResponseService $responder,
        private readonly ExploreMediaListing $explore,
    ) {}

    /**
     * Previous/Next within the Explore view named by `from` (see
     * {@see ExploreMediaListing::context()}), in Explore's order. Null when
     * that view does not list the item, so nothing is said about why.
     *
     * @param  array{filter: MediaFilter, return_path: string}  $context
     * @return array{previous: ?array<string, mixed>, next: ?array<string, mixed>}|null
     */
    public function inExplore(Media $media, User $viewer, array $context): ?array
    {
        $createdAt = $media->created_at;
        if ($createdAt === null) {
            return null;
        }
        $listing = fn (): Builder => $this->explore->cards($this->explore->visible($viewer, $context['filter']));
        if (! $listing()->whereKey($media->id)->exists()) {
            return null;
        }

        $newer = $listing()
            ->where(fn (Builder $seek) => $seek->where('media.created_at', '>', $createdAt)
                ->orWhere(fn (Builder $tie) => $tie->where('media.created_at', $createdAt)->where('media.id', '>', $media->id)))
            ->orderBy('media.created_at')->orderBy('media.id')
            ->first();
        $older = $listing()
            ->where(fn (Builder $seek) => $seek->where('media.created_at', '<', $createdAt)
                ->orWhere(fn (Builder $tie) => $tie->where('media.created_at', $createdAt)->where('media.id', '<', $media->id)))
            ->orderByDesc('media.created_at')->orderByDesc('media.id')
            ->first();

        return [
            'previous' => $this->presentInExplore($newer, $viewer, $context['return_path']),
            'next' => $this->presentInExplore($older, $viewer, $context['return_path']),
        ];
    }

    /**
     * @return array{ulid: string, href: string, type: string, image_url: ?string}|null
     */
    private function presentInExplore(?Media $neighbour, User $viewer, string $from): ?array
    {
        if (! $neighbour instanceof Media) {
            return null;
        }
        // Explore mixes everyone's items: only another person's page shows the
        // stable asset route a preload can match.
        $visitor = $neighbour->user_id !== $viewer->id && ! $viewer->isAdmin();

        return [
            'ulid' => $neighbour->ulid,
            'href' => route('media.view', ['ulid' => $neighbour->ulid, 'from' => $from], false),
            'type' => $neighbour->type->value,
            'image_url' => $visitor ? $this->responder->visitorDisplayUrl($neighbour) : null,
        ];
    }

    /**
     * @return array{previous: ?array<string, mixed>, next: ?array<string, mixed>}|null
     */
    public function around(Media $media, User $viewer, ?string $submitted = null): ?array
    {
        $owner = $media->user;
        $createdAt = $media->created_at;
        if (! $media->isGalleryMedia() || ! $owner instanceof User || $createdAt === null) {
            return null;
        }

        $character = null;
        if ($media->character_id !== null) {
            // A persona's gallery is its /c/{ulid} media tab, gated on the
            // persona's own audience, never on its owner's profile.
            $character = $media->character;
            if (! $character instanceof Character || ! $character->isViewableBy($viewer)) {
                return null;
            }
        } elseif (! $this->profiles->canListContent($viewer, $owner)) {
            return null;
        }

        $isOwner = $owner->is($viewer);
        if (! $isOwner || ! in_array($submitted, ['submitted', 'not_submitted'], true)) {
            $submitted = null;
        }
        $listing = fn (): Builder => $this->queries->media($owner, $viewer, $character, $submitted);
        if (! $listing()->whereKey($media->id)->exists()) {
            return null;
        }

        // Newest first, ties broken by id, as the gallery tab lists them.
        $newer = $listing()
            ->where(fn (Builder $seek) => $seek->where('media.created_at', '>', $createdAt)
                ->orWhere(fn (Builder $tie) => $tie->where('media.created_at', $createdAt)->where('media.id', '>', $media->id)))
            ->orderBy('media.created_at')->orderBy('media.id')
            ->first();
        $older = $listing()
            ->where(fn (Builder $seek) => $seek->where('media.created_at', '<', $createdAt)
                ->orWhere(fn (Builder $tie) => $tie->where('media.created_at', $createdAt)->where('media.id', '<', $media->id)))
            ->orderByDesc('media.created_at')->orderByDesc('media.id')
            ->first();

        // The owner's and an admin's pages show freshly signed storage URLs,
        // which no preload can match; a visitor's page shows the stable asset route.
        $visitor = $viewer->id !== $owner->id && ! $viewer->isAdmin();

        return [
            'previous' => $this->present($newer, $visitor, $isOwner, $submitted),
            'next' => $this->present($older, $visitor, $isOwner, $submitted),
        ];
    }

    /**
     * @return array{ulid: string, href: string, type: string, image_url: ?string}|null
     */
    private function present(?Media $neighbour, bool $visitor, bool $isOwner, ?string $submitted): ?array
    {
        if (! $neighbour instanceof Media) {
            return null;
        }

        return [
            'ulid' => $neighbour->ulid,
            'href' => route('media.view', ['ulid' => $neighbour->ulid, 'submitted' => $submitted], false),
            ...($isOwner ? ['submitted' => $neighbour->isSubmitted()] : []),
            'type' => $neighbour->type->value,
            'image_url' => $visitor ? $this->responder->visitorDisplayUrl($neighbour) : null,
        ];
    }
}
