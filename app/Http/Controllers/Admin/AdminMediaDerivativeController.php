<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MediaDerivativeKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ScanMediaDerivativesRequest;
use App\Http\Requests\Admin\SignDerivativeUploadRequest;
use App\Http\Requests\Admin\StartDerivativeRebuildRequest;
use App\Models\Media;
use App\Models\MediaDerivativeRebuild;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaDerivativeRebuildService;
use App\Services\Media\MediaDerivativeScanner;
use App\Services\Media\PhotoCopies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin thumbnail rebuild tool (docs/media/thumbnail-rebuild.md): lists media
 * whose derivative is missing or bad, and rebuilds one at a time from the
 * administrator's browser with the same code that made it at upload.
 */
class AdminMediaDerivativeController extends Controller
{
    public function __construct(
        private readonly MediaDerivativeScanner $scanner,
        private readonly MediaDerivativeRebuildService $rebuilds,
        private readonly PhotoCopies $photos,
    ) {}

    public function scan(ScanMediaDerivativesRequest $request): JsonResponse
    {
        $result = $this->scanner->scan($request->kind(), $request->cursor(), $request->limit(), $request->mediaType());
        // The page looks through thumbnails first, then display copies.
        if ($request->kind() === MediaDerivativeKind::Display && $result['next_cursor'] === null) {
            $this->photos->recordCheck();
        }

        return response()->json([
            'success' => true,
            'data' => $result['candidates'],
            'meta' => [
                'kind' => $request->kind()->value,
                'scanned' => $result['scanned'],
                'unchecked' => $result['unchecked'],
                'next_cursor' => $result['next_cursor'],
            ],
        ]);
    }

    public function start(StartDerivativeRebuildRequest $request, Media $media): JsonResponse
    {
        $kind = $request->kind();
        $rebuild = $this->rebuilds->start($this->admin($request), $media, $kind);
        $base = '/api/admin/media/derivative-rebuilds/'.$rebuild->ulid;

        return response()->json([
            'success' => true,
            'data' => [
                'rebuild' => $rebuild->ulid,
                'kind' => $kind->value,
                'method' => $kind->browserMethod($media),
                'max_edge' => $kind->maxEdge($media),
                'max_bytes' => $kind->maxBytes(),
                'source_url' => $base.'/source',
                'upload_url' => $base.'/upload',
                'complete_url' => $base.'/complete',
                'media' => [
                    'id' => $media->id,
                    'mime_type' => $media->mime_type,
                    'source_max_bytes' => $media->type->maxBytes(),
                ],
            ],
        ], 201);
    }

    /**
     * The source bytes, streamed same-origin so the browser can decode them
     * without the storage bucket's CORS rules and without tainting a canvas.
     * Approved media is read from its reviewed original.
     */
    public function source(Request $request, MediaDerivativeRebuild $rebuild, FileStorageService $storage): Response
    {
        $this->ownRebuild($request, $rebuild);
        $media = $this->rebuilds->sourceMedia($rebuild);
        abort_unless($media instanceof Media, 409, __('The media changed since this rebuild started. Scan again.'));

        $metadata = $storage->objectMetadata($media->disk, $rebuild->source_key);
        abort_unless($metadata !== null, 404, __('The original was not found in storage.'));
        abort_if($metadata['size'] > $media->type->maxBytes(), 422, __('The original exceeds the upload size limit.'));
        $stream = $storage->readStream($media->disk, $rebuild->source_key);
        abort_unless(is_resource($stream), 404, __('The original was not found in storage.'));

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $media->mime_type,
            'Content-Length' => (string) $metadata['size'],
            // Read by fetch(), never rendered as a page.
            'Content-Disposition' => 'attachment; filename="source"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function upload(SignDerivativeUploadRequest $request, MediaDerivativeRebuild $rebuild): JsonResponse
    {
        $this->ownRebuild($request, $rebuild);
        $signed = $this->rebuilds->presign($rebuild, $request->size());

        return response()->json(['success' => true, 'data' => ['url' => $signed['url'], 'headers' => $signed['headers']]]);
    }

    public function complete(Request $request, MediaDerivativeRebuild $rebuild): JsonResponse
    {
        $this->ownRebuild($request, $rebuild);
        $media = $this->rebuilds->complete($request, $this->admin($request), $rebuild);

        return response()->json(['success' => true, 'data' => ['media_id' => $media->id, 'status' => 'completed']]);
    }

    /** A rebuild is driven only by the administrator who started it. */
    private function ownRebuild(Request $request, MediaDerivativeRebuild $rebuild): void
    {
        abort_unless($rebuild->user_id !== null && $rebuild->user_id === $this->admin($request)->id, 404, __('Not found.'));
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
