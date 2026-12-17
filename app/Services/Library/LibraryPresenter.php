<?php

namespace App\Services\Library;

use App\Models\LibraryCollection;
use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Media\HlsService;
use App\Services\Media\MediaAssetResponder;
use App\Services\Media\PdqImageService;
use Illuminate\Support\Collection;

class LibraryPresenter
{
    public function __construct(private readonly LibraryAccess $access, private readonly HlsService $hls, private readonly MediaAssetResponder $assets) {}

    /** @return array<string, mixed> */
    public function collection(LibraryCollection $collection, User $viewer): array
    {
        $persona = $collection->relatedCharacter;
        $personaAvailable = $persona !== null && $persona->isViewableBy($viewer);

        return $this->collectionData($collection, $viewer, $personaAvailable);
    }

    /** @param Collection<int, LibraryCollection> $collections
     * @return list<array<string, mixed>>
     */
    public function collections(Collection $collections, User $viewer): array
    {
        $personaIds = $this->access->personas($viewer)
            ->whereIn('id', $collections->pluck('related_character_id')->filter()->unique())->pluck('id');

        return $collections->map(fn (LibraryCollection $collection): array => $this->collectionData(
            $collection, $viewer, $collection->relatedCharacter !== null && $personaIds->contains($collection->related_character_id),
        ))->values()->all();
    }

    /** @return array<string, mixed> */
    private function collectionData(LibraryCollection $collection, User $viewer, bool $personaAvailable): array
    {
        $persona = $collection->relatedCharacter;
        $owned = $collection->user_id === $viewer->id;

        return [
            'ulid' => $collection->ulid,
            'name' => $collection->name,
            'description' => $collection->description,
            'owned' => $owned,
            'member_ids' => $owned ? $collection->members->pluck('id')->all() : [],
            'related_persona' => $personaAvailable ? [
                'ulid' => $persona->ulid, 'display_name' => $persona->display_name,
                'href' => route('characters.view', ['ulid' => $persona->ulid], false),
            ] : null,
            'related_persona_unavailable' => ($collection->related_persona_linked || $collection->related_character_id !== null) && ! $personaAvailable,
        ];
    }

    /** @return array<string, mixed> */
    public function item(LibraryItem $item, User $viewer, bool $resolveHls = false): array
    {
        $media = $item->media;
        $available = $media === null || $this->access->canViewMedia($viewer, $media);
        $owned = $item->user_id === $viewer->id;

        return [
            'ulid' => $item->ulid,
            'title' => $item->title,
            'body' => $media === null ? $item->body : null,
            'source' => $item->source,
            'owned' => $owned,
            'available' => $available,
            // A saved Event item stops being downloadable when its uploader or
            // the Event stops allowing original downloads; it can still be viewed.
            'downloadable' => $media instanceof Media && $available && $media->isReady()
                && app(EventAccess::class)->canDownloadOriginal($viewer, $media),
            'member_ids' => $owned ? $item->members->pluck('id')->all() : [],
            'collection_ulids' => $owned ? $item->collections->pluck('ulid')->all() : [],
            'media' => $media instanceof Media && $available ? $this->media($item, $media, $viewer, $resolveHls) : null,
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }

    /**
     * A Previous/Next link to an item in the viewer's Library view, carrying
     * that view as the item page's return path. `image_url` is the photo its
     * page shows, for warming; null for notes, videos and unavailable media.
     *
     * @return array{ulid: string, href: string, type: string, image_url: ?string}
     */
    public function neighbour(LibraryItem $item, User $viewer, string $returnPath): array
    {
        $media = $item->media;
        $href = route('library.items.show', ['ulid' => $item->ulid], false);

        return [
            'ulid' => $item->ulid,
            'href' => $returnPath === '/library' ? $href : $href.'?from='.rawurlencode($returnPath),
            'type' => $media instanceof Media ? $media->type->value : 'note',
            'image_url' => $media instanceof Media && $this->access->canViewMedia($viewer, $media) ? $this->displayUrl($item, $media, $viewer) : null,
        ];
    }

    /**
     * The image the item page shows for a photo (its display copy when it has
     * one, as `media.url`); null for a video.
     */
    private function displayUrl(LibraryItem $item, Media $media, User $viewer): ?string
    {
        $variant = $media->isReady()
            ? $this->assets->displayVariant($media, previewOnly: ! app(EventAccess::class)->canDownloadOriginal($viewer, $media))
            : null;

        return $variant === null ? null : route('library.asset', ['ulid' => $item->ulid, 'variant' => $variant], false);
    }

    /** @return array<string, mixed> */
    private function media(LibraryItem $item, Media $media, User $viewer, bool $resolveHls): array
    {
        $live = $this->hls->liveStatus($media, $resolveHls);
        if (($live['status'] ?? null) === 'ready') {
            $live['master_url'] = route('library.live', ['ulid' => $item->ulid, 'path' => 'master.m3u8'], false);
        }
        $video = $media->type->isVideo() ? $this->hls->status($media, $resolveHls) : null;
        if (($video['status'] ?? null) === 'ready') {
            if ($video['thumbnails_url'] !== null) {
                $video['thumbnails_url'] = route('library.hls', ['ulid' => $item->ulid, 'path' => HlsService::THUMBNAILS], false);
            }
            $video['master_url'] = route('library.hls', ['ulid' => $item->ulid, 'path' => 'master.m3u8'], false);
        }

        return [
            'id' => $item->id, 'ulid' => $item->ulid,
            'character_id' => null, 'character' => null, 'interests' => [],
            'type' => $media->type->value, 'purpose' => 'library',
            'title' => $item->title, 'mime_type' => $media->mime_type, 'size_bytes' => $media->size_bytes,
            'audience' => 'specific', 'discoverable' => false, 'upload_status' => $media->upload_status,
            'video' => $video, 'live' => $live, 'display_crop' => PdqImageService::displayCrop($media),
            'created_at' => $item->created_at?->toIso8601String(),
        ] + $this->assets->imageUrls($media, 'library.asset', $item->ulid, previewOnly: ! app(EventAccess::class)->canDownloadOriginal($viewer, $media));
    }
}
