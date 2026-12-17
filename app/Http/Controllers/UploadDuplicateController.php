<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Http\Requests\Media\CheckUploadDuplicatesRequest;
use App\Services\Media\MediaDuplicateService;
use Illuminate\Http\JsonResponse;

class UploadDuplicateController extends Controller
{
    /** Only confirm submitted hashes. No reservations, object URLs or media details. */
    public function __invoke(CheckUploadDuplicatesRequest $request, MediaDuplicateService $duplicates): JsonResponse
    {
        // The event route binds only events visible to this account.
        $purpose = match ($request->route()->getName()) {
            'media.upload-duplicates' => MediaPurpose::Gallery,
            'library.upload-duplicates' => MediaPurpose::Library,
            'events.upload-duplicates' => MediaPurpose::Event,
        };

        return response()->json(['duplicates' => $duplicates->exactDuplicateHashes(
            $request->user(), $request->validated('hashes'), $purpose, $request->route('event'),
        )]);
    }
}
