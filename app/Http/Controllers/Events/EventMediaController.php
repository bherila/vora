<?php

namespace App\Http\Controllers\Events;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\SitePreference;
use App\Http\Controllers\Controller;
use App\Http\Requests\Events\EventMediaRequest;
use App\Http\Requests\Events\EventOriginalDownloadRequest;
use App\Http\Requests\Events\EventPhotoVariantsRequest;
use App\Http\Requests\Events\EventUploadRequest;
use App\Models\Event;
use App\Models\Media;
use App\Services\Events\EventAccess;
use App\Services\Events\EventDiscussions;
use App\Services\Events\EventGallery;
use App\Services\Events\EventMediaQueries;
use App\Services\Events\EventPhotoVersions;
use App\Services\Events\EventPresenter;
use App\Services\Favorites\FavoriteService;
use App\Services\FileStorageService;
use App\Services\Media\BulkDownloadArchive;
use App\Services\Media\CountedStream;
use App\Services\Media\HiddenItems;
use App\Services\Media\MediaAccessLog;
use App\Services\Media\MediaDuplicateService;
use App\Services\Media\MediaUploadService;
use App\Support\HideGraph;
use App\Support\InstanceFeatures;
use App\Support\PaginationMeta;
use App\Support\SiteFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EventMediaController extends Controller
{
    public function __construct(
        private readonly EventPresenter $presenter,
        private readonly FavoriteService $favorites,
        private readonly EventMediaQueries $queries,
        private readonly EventPhotoVersions $photoVersions,
        private readonly EventAccess $access,
        private readonly EventDiscussions $discussions,
        private readonly EventGallery $gallery,
        private readonly MediaAccessLog $accessLog,
        private readonly HiddenItems $hidden,
    ) {}

    public function index(EventMediaRequest $request): JsonResponse
    {
        $viewer = $request->user();
        $query = $this->gallery->matching($request)->with('tags');
        // Without a choice, the site's default order (Admin → Features): the
        // order things happened, or "recent" upload order for catching up.
        $sort = $request->validated('sort') ?? app(SiteFeatures::class)->preference(SitePreference::GallerySort);
        $page = ($sort === 'recent'
            ? $query->latest('media.created_at')->orderByDesc('media.id')
            : $query->orderBy('media.gallery_sort_at')->orderBy('media.id'))->paginate(24);
        $counts = $this->discussions->counts($viewer, $page->getCollection());
        $versions = $this->photoVersions->summaries($viewer, $page->getCollection());
        $saved = $viewer->libraryItems()->whereIn('media_id', $page->getCollection()->modelKeys())->pluck('ulid', 'media_id');
        $favorited = InstanceFeatures::enabled('favorites')
            ? array_flip($this->favorites->favoritedIdsFor($viewer, 'media', $page->getCollection()->modelKeys())) : [];

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (Media $media): array => $this->presenter->media($media, $viewer, isset($favorited[$media->id]), libraryItemUlid: $saved[$media->id] ?? null, photoVersions: $versions[$media->id] ?? null, discussionCount: $counts[$media->id] ?? null)),
            'tags' => $request->boolean('review') ? [] : $this->gallery->tags($request),
            'meta' => PaginationMeta::from($page),
        ]);
    }

    public function show(Request $request, string $ulid): JsonResponse
    {
        $media = $this->queries->visibleTo($request->user())->where('ulid', $ulid)->first();
        abort_unless($media instanceof Media, 404, 'Not found.');
        $favorited = InstanceFeatures::enabled('favorites')
            && $this->favorites->favoritedIdsFor($request->user(), 'media', [$media->id]) !== [];
        $libraryItemUlid = $request->user()->libraryItems()->where('media_id', $media->id)->value('ulid');

        $counts = $this->discussions->counts($request->user(), collect([$media]));
        $hide = $this->hidden->covering($request->user(), $media);
        $versions = $this->photoVersions->summaries($request->user(), collect([$media]), exceptHide: $hide?->set_ulid);

        return response()->json(['success' => true, 'data' => $this->presenter->media($media, $request->user(), $favorited, resolveHls: true, libraryItemUlid: $libraryItemUlid, photoVersions: $versions[$media->id] ?? null, discussionCount: $counts[$media->id] ?? null)
            + [
                'stats' => $this->accessLog->totals($media),
                // Hidden by this viewer, for themself: the viewer covers it until they choose to look.
                'viewer_hidden' => $hide === null ? null : $this->hidden->presentState($hide) + [
                    'next_ulid' => $hide->whole_photo ? null : $this->hidden->remainingVersion($request->user(), $media),
                ],
                'hidden_version_count' => $hide === null ? $this->hidden->hiddenVersions($request->user(), $media) : 0,
            ]]);
    }

    /**
     * The viewer showed this item. Counted once per person, item and day, and
     * not for the uploader; anyone who can see the item can see the total.
     */
    public function viewed(Request $request, string $ulid): JsonResponse
    {
        $media = $this->queries->visibleTo($request->user())->where('ulid', $ulid)->first();
        abort_unless($media instanceof Media, 404, 'Not found.');
        $this->accessLog->viewed($request->user(), $media);

        return response()->json(['success' => true, 'data' => $this->accessLog->totals($media)]);
    }

    /**
     * The uploader's per-item choice: follow the Event's original-download
     * setting, or allow or block downloads of this item whatever it says.
     */
    public function originalDownload(EventOriginalDownloadRequest $request, string $ulid): JsonResponse
    {
        $media = $this->queries->visibleTo($request->user())->where('ulid', $ulid)->first();
        abort_unless($media instanceof Media && $media->user_id === $request->user()->id, 404, 'Not found.');
        $media->forceFill(['original_download' => $request->validated('mode')])->save();

        return $this->show($request, $ulid);
    }

    public function variants(EventPhotoVariantsRequest $request, string $ulid): JsonResponse
    {
        $viewer = $request->user();
        $anchor = $this->photoVersions->visiblePhotos($viewer)->where('ulid', $ulid)->first();
        abort_unless($anchor instanceof Media, 404, 'Not found.');
        // Shown once, a hidden photo brings its own versions back with it, and nothing else.
        $exceptHide = $this->hidden->covering($viewer, $anchor)?->set_ulid;
        $query = HideGraph::excludeHidden($this->photoVersions->inGroup($this->photoVersions->visiblePhotos($viewer), $anchor), $viewer->id, $exceptHide);
        $preferred = $this->photoVersions->preferredOrder(clone $query)->value('media.ulid');
        $page = $this->photoVersions->preferredOrder($query)->with(['event.members:id', 'user', 'interests', 'tags'])->paginate(24);
        $counts = $this->discussions->counts($viewer, $page->getCollection());
        $versions = $this->photoVersions->summaries($viewer, $page->getCollection(), exceptHide: $exceptHide);
        $saved = $viewer->libraryItems()->whereIn('media_id', $page->getCollection()->modelKeys())->pluck('ulid', 'media_id');
        $favorited = InstanceFeatures::enabled('favorites')
            ? array_flip($this->favorites->favoritedIdsFor($viewer, 'media', $page->getCollection()->modelKeys())) : [];

        return response()->json([
            'success' => true,
            'data' => $page->getCollection()->map(fn (Media $media): array => $this->presenter->media($media, $viewer, isset($favorited[$media->id]), libraryItemUlid: $saved[$media->id] ?? null, photoVersions: $versions[$media->id] ?? null, discussionCount: $counts[$media->id] ?? null)),
            'meta' => PaginationMeta::from($page), 'preferred_ulid' => $preferred,
        ]);
    }

    public function upload(EventUploadRequest $request, Event $event, MediaUploadService $uploads, MediaDuplicateService $duplicates): JsonResponse
    {
        // Block a byte-identical re-upload to the same event before anything is
        // reserved or presigned, so the bytes are never sent twice.
        $existing = $duplicates->findExactDuplicateInEvent($request->user(), $request->validated('file_hash'), $event);
        if ($existing !== null) {
            return response()->json([
                'success' => false,
                'message' => 'You have already shared this file in this event.',
                'duplicate' => ['id' => $existing->id, 'ulid' => $existing->ulid, 'title' => $existing->title],
            ], 409);
        }

        $result = $uploads->createPendingUpload(
            $request->user(), MediaType::from($request->validated('type')),
            $request->validated('filename'), $request->validated('content_type'), $request->validated('title'), Audience::Everyone, [],
            wantsThumbnail: $request->boolean('has_thumbnail'), perceptualHash: $request->validated('perceptual_hash'),
            purpose: MediaPurpose::Event, discoverable: false, fileHash: $request->validated('file_hash'),
            expectedSizeBytes: (int) $request->validated('size'), thumbnailSizeBytes: $request->validated('thumbnail_size'), eventId: $event->id,
            photoMetadata: $request->validated('type') === 'photo' ? $request->validated('photo_metadata') : null,
            capturedAt: $request->validated('captured_at'), liveClip: $request->liveClip(),
            wantsDisplay: $request->displaySize() !== null, displaySizeBytes: $request->displaySize(),
        );
        $media = $result['media']->load(['event.members:id', 'user', 'interests']);

        return response()->json([
            'success' => true, 'data' => $this->presenter->media($media, $request->user()),
            'upload_url' => $result['upload_url'], 'upload_headers' => $result['upload_headers'],
            'thumbnail_upload_url' => $result['thumbnail_upload_url'], 'thumbnail_upload_headers' => $result['thumbnail_upload_headers'],
            'display_upload_url' => $result['display_upload_url'], 'display_upload_headers' => $result['display_upload_headers'],
            'live_upload_url' => $result['live_upload_url'], 'live_upload_headers' => $result['live_upload_headers'],
            'multipart' => [
                'enabled' => (bool) config('media.multipart.enabled', true) && $media->type->isVideo(),
                'threshold_bytes' => (int) config('media.multipart.threshold_bytes'), 'part_size_bytes' => (int) config('media.multipart.part_size_bytes'),
            ],
        ], 201);
    }

    public function download(Request $request, string $ulid, FileStorageService $storage): StreamedResponse
    {
        $media = $this->queries->visibleTo($request->user())->where('ulid', $ulid)->first();
        abort_unless($media instanceof Media && $media->isReady(), 404, 'Not found.');
        abort_unless($this->access->canDownloadOriginal($request->user(), $media), 403, 'The uploader has not allowed downloads of this item.');
        if ($media->hasLiveClip()) {
            // Both files of the Live Photo, through the ZIP path's own checks.
            return app(BulkDownloadArchive::class)->response($request->user(), 'events', [$media->ulid], 'event-media-'.$media->ulid.'.zip');
        }
        $stream = $storage->readStream($media->disk, $media->playbackObjectKey());
        abort_unless(is_resource($stream), 404, 'Not found.');
        $extension = $media->downloadExtension();
        $finished = $this->accessLog->downloadStarted($request->user(), $media);

        return response()->stream(static function () use ($stream, $finished): void {
            $sent = 0;
            try {
                $sent = CountedStream::send($stream);
            } finally {
                fclose($stream);
                $finished($sent, $sent > 0 && ! connection_aborted());
            }
        }, 200, [
            'Content-Type' => $media->mime_type,
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', 'event-media-'.$media->ulid.'.'.$extension),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
