<?php

namespace Tests\Feature\Uploads;

use App\Models\User;
use App\Support\RateLimits;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The upload limiters: private reserves and selection checks count per
 * account and destination kind, never per destination ulid, and the
 * superseded event and Library upload routes have buckets of their own.
 */
class UploadRateLimitTest extends TestCase
{
    /** @param  array<string, mixed>  $input */
    private function key(string $limiter, array $input, int $userId = 7): string
    {
        $request = Request::create('/api/uploads', 'POST', $input);
        $request->setUserResolver(fn (): User => (new User)->forceFill(['id' => $userId]));
        $limit = RateLimiter::limiter($limiter)($request);
        $this->assertInstanceOf(Limit::class, $limit);

        return (string) $limit->key;
    }

    public function test_reserve_and_duplicates_count_per_account_and_whitelisted_kind_never_per_ulid(): void
    {
        foreach (['upload-reserve' => RateLimits::UPLOAD_RESERVE_PER_MINUTE, 'upload-duplicates' => RateLimits::UPLOAD_DUPLICATES_PER_MINUTE] as $limiter => $perMinute) {
            $event = fn (): array => ['destination' => ['kind' => 'event', 'ulid' => (string) Str::ulid()]];
            $this->assertSame($this->key($limiter, $event()), $this->key($limiter, $event()), "{$limiter} must not key on the ulid.");
            $this->assertStringEndsWith(':event', $this->key($limiter, $event()));
            $this->assertNotSame($this->key($limiter, $event()), $this->key($limiter, ['destination' => ['kind' => 'profile']]));
            $this->assertNotSame($this->key($limiter, $event()), $this->key($limiter, $event(), userId: 8));

            // Anything that is not a kind shares one fixed bucket.
            $other = $this->key($limiter, ['destination' => ['kind' => 'elsewhere']]);
            $this->assertStringEndsWith(':other', $other);
            foreach ([[], ['destination' => ['kind' => 'Event']], ['destination' => ['kind' => ['event']]], ['destination' => 'event']] as $input) {
                $this->assertSame($other, $this->key($limiter, $input));
            }

            $request = Request::create('/api/uploads', 'POST');
            $request->setUserResolver(fn (): User => (new User)->forceFill(['id' => 7]));
            $this->assertSame($perMinute, RateLimiter::limiter($limiter)($request)->maxAttempts);
        }
    }

    public function test_upload_routes_use_their_own_named_limiters(): void
    {
        $expected = [
            'api/uploads' => 'throttle:upload-reserve',
            'api/uploads/duplicates' => 'throttle:upload-duplicates',
            'api/events/{event}/uploads' => 'throttle:event-upload-reserve',
            'api/library/uploads' => 'throttle:library-upload-reserve',
        ];
        foreach ($expected as $uri => $throttle) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route): bool => $route->uri() === $uri && in_array('POST', $route->methods(), true));
            $this->assertNotNull($route, "No POST {$uri} route.");
            $this->assertContains($throttle, $route->gatherMiddleware(), "POST {$uri} must use {$throttle}.");
        }
        $this->assertNotSame($this->key('event-upload-reserve', []), $this->key('library-upload-reserve', []));
    }
}
