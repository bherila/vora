<?php

namespace App\Http\Controllers;

use App\Support\MediaUploadContext;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Your media" (/me/media): everything the owner has uploaded outside events
 * and their Library, on every instance, event-only ones included, so uploads
 * they never submitted are never stranded where they can't see or delete them.
 * It lists through the owner media API (GET /api/media) like the Privacy check.
 */
class YourMediaController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('user.your-media', [
            'initialData' => [
                'yourMedia' => [
                    'characters' => MediaUploadContext::forUser($request->user())['characters'],
                ],
            ],
        ]);
    }
}
