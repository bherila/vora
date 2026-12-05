<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Records that the account saved the profile step before its first upload,
 * whether it changed anything or kept what it had. Skipping the step records
 * nothing, so the next upload asks again. The fields themselves are saved
 * through the existing /api/account and profile-picture endpoints, so there is
 * no second set of profile validation.
 */
class ProfileSetupController extends Controller
{
    public function complete(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->profile_setup_at === null) {
            $user->forceFill(['profile_setup_at' => now()])->save();
        }

        return response()->json(['success' => true]);
    }
}
