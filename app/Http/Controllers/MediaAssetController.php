<?php

namespace App\Http\Controllers;

use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaAssetResponder;
use App\Services\Moderation\RestrictionGate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams visitor-facing images without exposing their legacy storage keys.
 * Those keys may contain the uploader's numeric user id, so redirecting to a
 * presigned object URL would still leak the identity after the redirect.
 * Approved images are cacheable for a short, private window; see
 * {@see MediaAssetResponder}.
 */
class MediaAssetController extends Controller
{
    public function __construct(
        private readonly MediaAssetResponder $assets,
        private readonly RestrictionGate $restrictions,
    ) {}

    public function show(Request $request, string $ulid, string $variant): Response
    {
        $media = Media::query()->where('ulid', $ulid)->first();
        $this->authorizeOr404('view', $media);
        abort_unless($media instanceof Media && $media->isReady(), 404, 'Not found.');

        $viewer = $request->user();
        if ($viewer instanceof User
            && $media->user_id !== $viewer->id
            && $this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            abort(403, 'Your account is restricted from viewing media.');
        }
        $isOwnerOrAdmin = $viewer instanceof User
            && ($viewer->id === $media->user_id || $viewer->isAdmin());

        return $this->assets->respond($request, $media, $variant, allowVideoOriginal: $isOwnerOrAdmin);
    }
}
