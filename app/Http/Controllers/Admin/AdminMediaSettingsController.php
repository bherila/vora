<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateMediaSettingsRequest;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;

/**
 * Instance-wide media display settings. Today that is one switch: whether
 * Explore media cards name who shared each item. The admin media page
 * reads the current value from its initial data.
 */
class AdminMediaSettingsController extends Controller
{
    public function __invoke(UpdateMediaSettingsRequest $request, SettingsService $settings): JsonResponse
    {
        $settings->setExploreShowsUploader($request->boolean('explore_show_uploader'));

        return response()->json([
            'success' => true,
            'data' => ['explore_show_uploader' => $settings->exploreShowsUploader()],
        ]);
    }
}
