<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Http\Requests\Uploads\CheckPrivateUploadDuplicatesRequest;
use App\Http\Requests\Uploads\ChooseBatchDestinationRequest;
use App\Http\Requests\Uploads\DiscardUploadsRequest;
use App\Http\Requests\Uploads\PrivateUploadRequest;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\ChatConversation;
use App\Models\Event;
use App\Models\Media;
use App\Models\UploadBatch;
use App\Models\User;
use App\Services\Chat\ChatGate;
use App\Services\Events\EventAccess;
use App\Services\Events\EventCaptureWindow;
use App\Services\Media\AccountStorageQuota;
use App\Services\Media\MediaDuplicateService;
use App\Services\Media\MediaResponseService;
use App\Services\Media\MediaService;
use App\Services\Media\MediaUploadService;
use App\Services\Privacy\PrivacyAuditor;
use App\Services\Uploads\UploadBatches;
use App\Services\Uploads\UploadReminders;
use App\Services\Uploads\UploadReuse;
use App\Services\Uploads\UploadSubmitService;
use App\Support\CaptureTime;
use App\Support\InstanceFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Upload now, share on Submit (docs/media/upload-draft-review.md). Files are
 * reserved privately ("Only me", not submitted) for an intended destination,
 * uploaded and completed through the ordinary media routes, and shared only
 * when the owner submits them. Everything here is the caller's own media.
 */
class UploadController extends Controller
{
    /** Unsubmitted uploads one discard call deletes; the response says how many remain. */
    public const DISCARD_LIMIT = 500;

    public function __construct(
        private readonly MediaUploadService $uploads,
        private readonly MediaDuplicateService $duplicates,
        private readonly MediaResponseService $responder,
        private readonly PrivacyAuditor $auditor,
        private readonly AccountStorageQuota $quota,
        private readonly UploadBatches $batches,
        private readonly UploadReuse $reuse,
        private readonly UploadReminders $reminders,
        private readonly EventCaptureWindow $captureWindow,
    ) {}

    /**
     * Reserve a private upload and return its presigned URLs, as POST
     * /api/media does. The destination's strategy authorized it (resolving
     * it), owns the exact-duplicate scope, which the owner's unsubmitted
     * uploads join, and re-checks its ACL under its lock.
     */
    public function reserve(PrivateUploadRequest $request): JsonResponse
    {
        $user = $request->user();
        $destination = $request->destination();
        $batch = strtolower((string) $request->validated('upload_batch'));

        $chat = $request->validated('chat_conversation');
        if ($chat !== null) {
            abort_unless(InstanceFeatures::enabled('chat') && $request->liveClip() === null, 404);
            $thread = ChatConversation::where('ulid', $chat)->firstOrFail();
            $other = User::find($thread->otherUserId($user->id));
            abort_unless($other instanceof User && app(ChatGate::class)->mayCreateOrSend($user, $other), 404);
        }
        $existing = $chat !== null ? null : $this->duplicates->findExactDuplicateForPrivateUpload($user, $request->validated('file_hash'), $destination);
        if ($existing !== null) {
            return response()->json([
                'success' => false,
                'message' => __('You have already uploaded this file.'),
                'duplicate' => [
                    'ulid' => $existing->ulid, 'title' => $existing->title, 'where' => $this->reuse->where($existing),
                    ...$this->libraryLink($user, $existing),
                    'reusable' => $destination !== null && $this->reuse->refusal($user, $existing, $destination, null, $destination->isSharedCollection()) === null,
                ],
            ], 409);
        }

        $result = DB::transaction(function () use ($request, $user, $destination, $batch, $chat): array {
            $locked = $this->quota->lock($user);
            $destination?->strategy->lockForReserve($locked, $destination);
            if ($chat === null) {
                $this->batches->reserve($locked, $batch, $destination);
            }

            $id = $request->validated('upload_request_id');
            $hash = hash('sha256', json_encode($request->validated(), JSON_THROW_ON_ERROR));
            if ($id !== null) {
                // Look before locking: under MariaDB a locking read that finds
                // nothing locks the gap where the row would go, and two people
                // reserving at once would deadlock on each other's gap. The
                // account lock already keeps this id from being added meanwhile.
                $priorId = Media::withTrashed()->where('user_id', $locked->id)->where('upload_request_id', $id)->value('id');
                if ($priorId !== null) {
                    $prior = Media::withTrashed()->whereKey($priorId)->lockForUpdate()->firstOrFail();
                    abort_unless($prior->upload_request_hash === $hash && ($prior->submitted_at === null || $prior->purpose === MediaPurpose::Chat), 409);

                    return ['replayed' => true] + $this->uploads->signPending(
                        $prior, $request->validated('thumbnail_size') !== null ? (int) $request->validated('thumbnail_size') : null,
                        $request->displaySize(),
                    );
                }
            }

            // An Event's capture-time rule, before any URL is signed. Submit
            // checks again, so a later change of Event is held to it too.
            $event = $destination?->event;
            if ($event !== null) {
                $this->captureWindow->assertAccepts($event, $locked, CaptureTime::parse($request->validated('captured_at'), $event->timezone));
            }

            $result = $this->uploads->createPendingUpload(
                $locked,
                MediaType::from($request->validated('type')),
                $request->validated('filename'),
                $request->validated('content_type'),
                $request->validated('title'),
                $request->audience(),
                [],
                (bool) $request->validated('has_thumbnail', false),
                $request->validated('perceptual_hash'),
                purpose: $chat === null ? MediaPurpose::Gallery : MediaPurpose::Chat,
                discoverable: false,
                fileHash: $request->validated('file_hash'),
                expectedSizeBytes: (int) $request->validated('size'),
                thumbnailSizeBytes: $request->validated('thumbnail_size') !== null ? (int) $request->validated('thumbnail_size') : null,
                photoMetadata: $request->validated('type') === 'photo' ? $request->validated('photo_metadata') : null,
                capturedAt: $request->validated('captured_at'),
                uploadBatch: $batch,
                liveClip: $request->liveClip(),
                wantsDisplay: $request->displaySize() !== null,
                displaySizeBytes: $request->displaySize(),
                submitted: $chat !== null,
                sourcePath: $request->validated('source_path'),
            );
            if ($id !== null) {
                $result['media']->forceFill(['upload_request_id' => $id, 'upload_request_hash' => $hash])->saveQuietly();
            }

            return $result;
        }, attempts: 3); // MariaDB can still pick a victim among the first rows of an empty table.

        $media = $result['media'];
        // A reserve is progress for an opted-in reminder of this batch.
        if ($chat === null) {
            $this->reminders->touch($user->id, $batch);
        }
        if (! isset($result['replayed'])) {
            $this->auditor->recordCreation($media, $user, $media->privacySnapshot(), $request);
        }
        $media->load('interests');

        return response()->json([
            'success' => true,
            'data' => $this->responder->forUploader($this->responder->item($media, includeOriginalVideoUrl: true), $media, $user),
            'upload_batch' => $batch,
            'destination' => $destination?->toArray(),
            'upload_url' => $result['upload_url'],
            'upload_url_ttl_seconds' => (int) config('media.upload_url_ttl', 30) * 60,
            'upload_headers' => $result['upload_headers'],
            'thumbnail_upload_url' => $result['thumbnail_upload_url'],
            'thumbnail_upload_headers' => $result['thumbnail_upload_headers'],
            'display_upload_url' => $result['display_upload_url'],
            'display_upload_headers' => $result['display_upload_headers'],
            'live_upload_url' => $result['live_upload_url'],
            'live_upload_headers' => $result['live_upload_headers'],
            'multipart' => [
                'enabled' => (bool) config('media.multipart.enabled', true) && $media->type->isVideo(),
                'threshold_bytes' => (int) config('media.multipart.threshold_bytes'),
                'part_size_bytes' => (int) config('media.multipart.part_size_bytes'),
            ],
        ], 201);
    }

    /**
     * The selection check: `duplicates` are the hashes a private reserve to
     * this destination would refuse; `matches` name the owner's own uploads
     * with each hash (never another account's, never deleted ones, never a
     * numeric id) and whether Submit to this destination can include them.
     */
    public function duplicates(CheckPrivateUploadDuplicatesRequest $request): JsonResponse
    {
        $user = $request->user();
        $destination = $request->destination();
        if ($request->has('draft_ulids')) {
            $event = $destination?->event;
            abort_unless($event instanceof Event, 422);

            $ulids = $request->validated('draft_ulids');
            $outside = [];
            if ($this->captureWindow->appliesTo($event, $user)) {
                $drafts = Media::query()->where('user_id', $user->id)->where('purpose', MediaPurpose::Gallery->value)
                    ->whereNull('submitted_at')->whereIn('ulid', $ulids)->orderBy('id')->get(['ulid', 'reported_captured_at']);
                foreach ($drafts as $draft) {
                    $refusal = $this->captureWindow->refusalForReported($event, $user, $draft->reported_captured_at);
                    if ($refusal !== null) {
                        $outside[] = ['ulid' => $draft->ulid, 'message' => $refusal];
                    }
                }
            }

            return response()->json([
                'already_in_event' => $this->duplicates->draftsAlreadyInEvent($user, $event, $ulids),
                // Drafts this Event's capture-time rule would refuse at Submit.
                'outside_window' => $outside,
            ]);
        }
        $shared = $destination?->isSharedCollection() ?? false;
        $hashes = $request->hashes();

        $matches = [];
        foreach ($this->duplicates->ownMatches($user, $hashes) as $hash => $rows) {
            $matches[$hash] = array_map(fn (Media $media): array => [
                'ulid' => $media->ulid,
                'where' => $this->reuse->where($media),
                ...$this->libraryLink($user, $media),
                'reusable' => $destination !== null && $this->reuse->refusal($user, $media, $destination, $request->characterId(), $shared) === null,
            ], $rows);
        }

        return response()->json([
            'duplicates' => $this->duplicates->exactDuplicateHashesForPrivateUpload($user, $hashes, $destination),
            'matches' => (object) $matches,
        ]);
    }

    /** @return array{library_item_ulid?: string} */
    private function libraryLink(User $user, Media $media): array
    {
        if ($media->purpose !== MediaPurpose::Library) {
            return [];
        }

        // Library URLs take the owner's item ULID, not the underlying media ULID.
        $item = $media->relationLoaded('libraryItems')
            ? $media->libraryItems->firstWhere('user_id', $user->id)
            : $user->libraryItems()->where('media_id', $media->id)->first();

        return $item === null ? [] : ['library_item_ulid' => $item->ulid];
    }

    /** Save a late choice for resume. Only Submit can publish or move media. */
    public function choose(ChooseBatchDestinationRequest $request, string $batch): JsonResponse
    {
        $destination = $request->destination();
        DB::transaction(function () use ($request, $batch, $destination): void {
            $owner = $this->quota->lock($request->user());
            $destination->strategy->lockForReserve($owner, $destination);
            $this->batches->choose($owner, $batch, $destination);
        });

        return response()->json(['success' => true]);
    }

    public function commit(SubmitUploadsRequest $request, UploadSubmitService $submit): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $submit->submit($request->user(), $request)]);
    }

    /**
     * Resume: the caller's upload sessions that still have unsubmitted
     * uploads, newest first, with where each was meant to go.
     */
    public function batches(Request $request): JsonResponse
    {
        $user = $request->user();
        $batches = UploadBatch::query()->where('user_id', $user->id)
            ->whereExists(fn ($rows) => $rows->selectRaw('1')->from('media')
                ->whereColumn('media.upload_batch', 'upload_batches.batch')
                ->whereColumn('media.user_id', 'upload_batches.user_id')
                ->whereNull('media.submitted_at')->whereNull('media.deleted_at'))
            ->with(['event', 'collection:id,ulid,name'])
            ->latest('updated_at')->latest('id')->limit(50)->get();
        $counts = $this->batchCounts($user, $batches->pluck('batch')->all());

        return response()->json(['success' => true, 'data' => $batches->map(fn (UploadBatch $batch): array => [
            ...$this->batchPayload($batch, $user),
            ...$counts[$batch->batch],
        ])->values()]);
    }

    /**
     * Count only this owner's live rows. A reservation isn't an upload, and
     * a committed chunk counts even if the browser never got the response.
     *
     * @param  list<string>  $batches
     * @return array<string, array{not_submitted_count: int, pending_count: int, submitted_count: int}>
     */
    private function batchCounts(User $user, array $batches): array
    {
        $counts = array_fill_keys($batches, ['not_submitted_count' => 0, 'pending_count' => 0, 'submitted_count' => 0]);
        $rows = Media::query()->where('user_id', $user->id)->whereIn('upload_batch', $batches)
            ->selectRaw('upload_batch, COUNT(*) AS total, COUNT(submitted_at) AS submitted')
            ->selectRaw("SUM(CASE WHEN submitted_at IS NULL AND upload_status = 'ready' THEN 1 ELSE 0 END) AS ready")
            ->groupBy('upload_batch')->toBase()->get();
        foreach ($rows as $row) {
            $drafts = (int) $row->total - (int) $row->submitted;
            $counts[$row->upload_batch] = [
                'not_submitted_count' => $drafts,
                'pending_count' => $drafts - (int) $row->ready,
                'submitted_count' => (int) $row->submitted,
            ];
        }

        return $counts;
    }

    /** One session's unsubmitted uploads and its intended destination. */
    public function batch(Request $request, string $batch): JsonResponse
    {
        abort_unless(Str::isUuid($batch), 404, __('Not found.'));
        $user = $request->user();
        $record = $this->batches->find($user, $batch);
        abort_unless($record instanceof UploadBatch, 404, __('Not found.'));
        $record->load(['event', 'collection:id,ulid,name']);

        $page = Media::query()->where('user_id', $user->id)->where('upload_batch', $record->batch)->whereNull('submitted_at')
            ->with(['character:id,display_name', 'interests'])->withCount('audienceMembers')
            ->oldest('id')->paginate(100);

        return response()->json([
            'success' => true,
            'batch' => [
                ...$this->batchPayload($record, $user),
                ...$this->batchCounts($user, [$record->batch])[$record->batch],
            ],
            ...$this->responder->page($page, includeOriginalVideoUrls: true, uploader: $user),
        ]);
    }

    /**
     * Delete the caller's unsubmitted uploads: one batch, or all of them.
     * Submitted uploads are never selected. Bounded per call; `remaining`
     * says whether to call again.
     */
    public function discard(DiscardUploadsRequest $request, MediaService $media): JsonResponse
    {
        $user = $request->user();
        assert($user instanceof User);
        $scope = fn () => Media::query()->where('user_id', $user->id)->whereNull('submitted_at')
            ->when($request->batch() !== null, fn ($rows) => $rows->where('upload_batch', $request->batch()))
            ->when($request->has('media_id'), fn ($rows) => $rows->whereKey($request->integer('media_id')))
            ->when($request->has('media_ids'), fn ($rows) => $rows->whereKey($request->validated('media_ids')));

        // A stale tab may be discarding a batch or removing a tile another
        // tab has just submitted. Select and delete under Submit's locks.
        $whole = ! $request->has('media_id') && ! $request->has('media_ids');
        $batch = $request->batch();
        $deleted = DB::transaction(function () use ($scope, $media, $user, $whole, $batch): int {
            $locked = $this->quota->lock($user);
            $rows = $scope()->orderBy('id')->limit(self::DISCARD_LIMIT)->lockForUpdate()->get();
            foreach ($rows as $row) {
                $media->softDelete($row);
            }

            // An empty batch alone cannot tell a reopened device whether to
            // discard photos it kept before their first reservation.
            if ($whole && $batch !== null) {
                $this->batches->discard($locked, $batch);
            } elseif ($whole) {
                $batches = $rows->pluck('upload_batch')->filter()->unique();
                UploadBatch::query()->where('user_id', $locked->id)->whereIn('batch', $batches)->update(['discarded' => true]);
            }

            return $rows->count();
        });
        // Discarding a whole batch is a deliberate stop: no reminder for it.
        if ($whole && $batch !== null) {
            $this->reminders->stop($user->id, $batch);
        }

        return response()->json([
            'success' => true,
            'deleted_count' => $deleted,
            'remaining' => $scope()->count(),
        ]);
    }

    /** @return array{upload_batch: string, discarded: ?bool, destination: array{kind: string, ulid: ?string, name: ?string}, updated_at: ?string} */
    private function batchPayload(UploadBatch $batch, User $user): array
    {
        // An event the owner can no longer see is not named.
        $event = $batch->event instanceof Event && app(EventAccess::class)->canView($user, $batch->event) ? $batch->event : null;

        return [
            'upload_batch' => $batch->batch,
            'discarded' => $batch->discarded,
            'destination' => [
                'kind' => $batch->destination_kind?->value ?? 'unassigned',
                'ulid' => $event?->ulid ?? $batch->collection?->ulid,
                'name' => $event?->name ?? $batch->collection?->name,
            ],
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];
    }
}
