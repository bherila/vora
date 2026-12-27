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
 * Serves visitor-facing images after MediaPolicy and the MediaView restriction
 * allow it. The rule for leaving PHP out of the byte path: an approved image
 * whose storage key is opaque (only the media ULID, see MediaObjectKeys) is
 * redirected to a short-lived presigned storage URL; a legacy key, which
 * contains the uploader's numeric user id, is never revealed and is streamed
 * instead, because the redirect target would link the image to an account and
 * personas are pseudonymous. Run `media:rekey-opaque` to move legacy keys.
 * Caching and lifetimes are described on {@see MediaAssetResponder}.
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
        abort_unless($media instanceof Media && $media->isReady(), 404, __('Not found.'));

        $viewer = $request->user();
        if ($viewer instanceof User
            && $media->user_id !== $viewer->id
            && $this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            abort(403, __('Your account is restricted from viewing media.'));
        }
        $isOwnerOrAdmin = $viewer instanceof User
            && ($viewer->id === $media->user_id || $viewer->isAdmin());

        return $this->assets->respond($request, $media, $variant, allowVideoOriginal: $isOwnerOrAdmin);
    }
}
