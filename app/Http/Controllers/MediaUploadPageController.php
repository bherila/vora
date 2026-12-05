<?php

namespace App\Http\Controllers;

use App\Services\Media\MediaResponseService;
use App\Support\MediaUploadContext;
use App\Support\ProfileSetup;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The full-page profile media uploader. Uploads still go through the
 * throttled /api/media endpoints; this only renders the page and its context.
 */
class MediaUploadPageController extends Controller
{
    public function __construct(private readonly MediaResponseService $mediaResponder) {}

    public function __invoke(Request $request): View
    {
        $user = $request->user();

        return view('media.upload', [
            'initialData' => [
                'mediaUpload' => MediaUploadContext::forUser($user),
                'profileSetup' => ProfileSetup::payload($user, $this->mediaResponder),
            ],
        ]);
    }
}
