<?php

namespace App\Services\Events;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Call under the editing operation's row locks, after resolving its current scope. */
final class EventEditReview
{
    /** @param array<string,mixed> $summary */
    public static function check(User $actor, string $operation, ?string $token, mixed $snapshot, array $summary): ?JsonResponse
    {
        $key = 'event-edit:'.$operation.':'.$actor->id.':';
        $digest = hash('sha256', serialize($snapshot));
        if ($token === null) {
            $nonce = Str::random(48);
            Cache::put($key.$nonce, $digest, now()->addMinutes(10));

            return response()->json(['data' => [...$summary, 'confirmation' => $nonce]])->header('Cache-Control', 'private, no-store');
        }
        abort_unless(Cache::pull($key.$token) === $digest, 409, __('The selection changed or the review expired. Preview again.'));

        return null;
    }
}
