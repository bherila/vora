<?php

namespace App\Http\Controllers;

use App\Support\MediaUploadContext;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Privacy check page: the owner's profile media grouped by who can see
 * it, so they can review what they share. It lists through the owner media
 * API (GET /api/media), so this only renders the page and its persona options.
 */
class PrivacyCheckController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('user.privacy-check', [
            'initialData' => [
                'privacyCheck' => [
                    'characters' => MediaUploadContext::forUser($request->user())['characters'],
                ],
            ],
        ]);
    }
}
