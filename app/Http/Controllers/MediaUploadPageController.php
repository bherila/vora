<?php

namespace App\Http\Controllers;

use App\Support\MediaUploadContext;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The full-page profile media uploader. Uploads still go through the
 * throttled /api/media endpoints; this only renders the page and its context.
 */
class MediaUploadPageController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('media.upload', [
            'initialData' => [
                'mediaUpload' => MediaUploadContext::forUser($request->user()),
            ],
        ]);
    }
}
