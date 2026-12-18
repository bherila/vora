<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Models\ChatMessage;
use App\Models\Media;
use App\Models\Report;
use App\Models\User;
use App\Services\Chat\ChatGate;
use App\Services\Chat\ChatPhotos;
use App\Services\Events\EventAccess;
use App\Services\Library\LibraryAccess;
use App\Services\Library\LibraryService;
use App\Services\Media\AccountStorageQuota;
use App\Services\Media\MediaAssetResponder;
use App\Services\Media\PrivatePlayback;
use App\Services\Moderation\RestrictionGate;
use App\Support\InstanceFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ChatPhotoController extends Controller
{
    public function __construct(private readonly ChatGate $gate, private readonly MediaAssetResponder $assets) {}

    public function choices(Request $request, ChatPhotos $photos): JsonResponse
    {
        $page = $photos->owned($request->user())->where('purpose', '!=', 'chat')->orderByDesc('id')->simplePaginate(24);

        return response()->json(['success' => true, 'data' => $page->getCollection()->map(fn (Media $media) => [
            'id' => $media->ulid, 'video' => $media->type->isVideo(), 'title' => $media->title ?: $media->original_filename,
        ]), 'more' => $page->hasMorePages()])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, string $photo, ChatPhotos $photos): Response
    {
        return $this->stream($request, $photos->owned($request->user())->where('purpose', '!=', 'chat')->where('ulid', $photo)->firstOrFail());
    }

    public function show(Request $request, string $message): Response
    {
        return $this->stream($request, $this->resolve($request->user(), $message));
    }

    public function play(Request $request, string $ulid, string $path, PrivatePlayback $playback): Response
    {
        $reported = $request->routeIs('reports.attachment');
        $media = $reported ? $this->evidence(Report::findOrFail($ulid)) : $this->resolve($request->user(), $ulid);
        abort_if($media->isRejected(), 404);

        return $playback->respond($request, $media, $ulid, $path, privateRoute: $reported ? 'reports.attachment' : 'chat.attachment');
    }

    public function reported(Request $request, Report $report): Response
    {
        return $this->stream($request, $this->evidence($report));
    }

    private function evidence(Report $report): Media
    {
        abort_unless($report->reportable_type === 'chat_message', 404);
        $message = ChatMessage::findOrFail($report->reportable_id);

        return Media::withTrashed()->findOrFail($message->media_id);
    }

    private function stream(Request $request, Media $media): Response
    {
        abort_if($media->isRejected() || ! $media->isReady(), 404);
        if ($media->type->isVideo() || ($request->query('size') === 'tile' && $media->playbackThumbnailKey() !== null)) {
            return $this->assets->respond($request, $media, 'thumbnail', privateChat: true);
        }
        $variant = $media->playbackDisplayKey() !== null ? 'display' : 'original';
        if ($variant === 'original' && ! app(EventAccess::class)->canDownloadOriginal($request->user(), $media)) {
            $variant = 'thumbnail';
        }

        return $this->assets->respond($request, $media, $variant, privateChat: true);
    }

    private function resolve(User $user, string $id, bool $lock = false): Media
    {
        $message = ChatMessage::query()->unexpired()->where('ulid', $id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        abort_unless($this->gate->mayRead($user, $message->conversation)
            && ($message->sender_user_id === $user->id || $message->viewed_at !== null)
            && ! app(RestrictionGate::class)->denies($user, RestrictionCapability::MediaView), 404);
        $photo = Media::query()->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($message->media_id);
        abort_unless($photo->user_id === $message->sender_user_id && $photo->isReady() && ($photo->isApprovedContent() || $photo->isGalleryHidden()), 404);

        return $photo;
    }

    public function save(Request $request, string $message, AccountStorageQuota $quota, LibraryService $library): JsonResponse
    {
        return DB::transaction(function () use ($request, $message, $quota, $library): JsonResponse {
            $user = $quota->lock($request->user());
            abort_unless($user->canUseLibrary(), 403);
            $photo = $this->resolve($user, $message, true);
            abort_unless(app(EventAccess::class)->canDownloadOriginal($user, $photo), 403);
            $item = $library->referenceMedia($user, $photo, $photo->type->isVideo() ? 'Private video' : 'Private photo');

            return response()->json(['success' => true, 'data' => ['url' => '/library/items/'.$item->ulid]]);
        }, 3);
    }

    public function links(Request $request, string $message, LibraryAccess $access): JsonResponse
    {
        $user = $request->user();
        $photo = $this->resolve($user, $message);
        $copies = Media::withTrashed()->where('original_object_id', $photo->original_object_id);
        abort_if($photo->original_object_id === null, 404);
        $item = InstanceFeatures::enabled('library') ? $user->libraryItems()->whereIn('media_id', (clone $copies)->select('media.id'))->first() : null;
        $links = [];
        if ($item) {
            $links['Library'] = '/library/items/'.$item->ulid;
        }
        // Deduplication is never a grant. Reapply ordinary audience and block
        // rules, even to an organizer, before returning a destination.
        $rows = $copies->withoutTrashed()->whereNull('character_id')->whereIn('purpose', ['gallery', 'event'])
            ->where('moderation_status', 'approved')->where('upload_status', 'ready')->with(['event', 'user'])->limit(24)->get();
        foreach ($rows as $copy) {
            if (! $access->canSeeSource($user, $copy)) {
                continue;
            }
            if ($copy->purpose === MediaPurpose::Event && InstanceFeatures::enabled('events')) {
                $links['Event gallery'] = '/events?item='.$copy->ulid;
            } elseif ($copy->isGalleryMedia() && InstanceFeatures::enabled('galleries')) {
                $links['Gallery'] = '/m/'.$copy->ulid;
                $links['Profile'] = '/users/'.$copy->user_id;
            }
        }

        return response()->json(['success' => true, 'data' => ['video' => $photo->type->isVideo(), 'links' => $links, 'can_save' => ! $item && $user->canUseLibrary() && app(EventAccess::class)->canDownloadOriginal($user, $photo)]])->header('Cache-Control', 'private, no-store');
    }
}
