<?php

namespace App\Http\Controllers;

use App\Services\Media\MediaResponseService;
use App\Support\ProfileSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The profile step an account sees before it first shares something (see
 * ProfileSetup). The fields themselves are saved through the existing
 * /api/account and profile-picture endpoints, so there is no second set of
 * profile validation; this only reads the step and records that it was saved.
 */
class ProfileSetupController extends Controller
{
    /** What the step starts from, or null once the account has saved it. */
    public function show(Request $request, MediaResponseService $mediaResponder): JsonResponse
    {
        return response()->json(['data' => ProfileSetup::payload($request->user(), $mediaResponder)]);
    }

    /**
     * Records that the account saved the step, whether it changed anything or
     * kept what it had. Skipping records nothing, so the next share asks again.
     */
    public function complete(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->profile_setup_at === null) {
            $user->forceFill(['profile_setup_at' => now()])->save();
        }

        return response()->json(['success' => true]);
    }
}
