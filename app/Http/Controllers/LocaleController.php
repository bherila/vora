<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateLocaleRequest;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Http\JsonResponse;

class LocaleController extends Controller
{
    /** Keeps the chosen language in this browser, and on the account when signed in. */
    public function update(UpdateLocaleRequest $request): JsonResponse
    {
        $locale = $request->validated('locale');
        $user = $request->user();
        if ($user instanceof User) {
            $user->forceFill(['locale' => $locale])->saveQuietly();
        }
        Locales::remember($locale);

        return response()->json(['success' => true, 'data' => ['locale' => $locale]]);
    }
}
