<?php

namespace App\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Named rate limiters. Each keys its own bucket: an unprefixed `throttle:N,M`
 * shares one per-user (or per-IP) counter with every other unprefixed throttle,
 * so routes must use either a prefixed throttle or one of these.
 */
final class RateLimits
{
    /** Writes one account (or, for a guest, one IP) may make across the web app per minute. */
    public const WEB_WRITES_PER_MINUTE = 300;

    /**
     * Review-queue reads one administrator may make per minute: list pages
     * (which queue background lookups) and processing-state polls. A page
     * load, a few "Load more" clicks and one page's bounded polling stay far
     * below it.
     */
    public const ADMIN_MEDIA_REVIEW_PER_MINUTE = 120;

    /**
     * The admin derivative rebuild tool (docs/media/thumbnail-rebuild.md), per
     * administrator and per step, each in its own bucket. A scan batch costs
     * up to MediaDerivativeScanner::MAX_BATCH storage HEADs per key; the other
     * steps are one per item, and the page rebuilds two items at a time.
     *
     * @var array<string, int>
     */
    public const ADMIN_DERIVATIVE_PER_MINUTE = [
        'admin-derivative-scan' => 30,
        'admin-derivative-start' => 120,
        'admin-derivative-source' => 120,
        'admin-derivative-upload' => 120,
        'admin-derivative-complete' => 120,
    ];

    /**
     * Submit (POST /api/uploads/commit), per account: each call sends up to
     * 100 files and may announce them to followers, so a batch of a few
     * thousand fits while a script cannot fan out notifications.
     */
    public const UPLOAD_SUBMIT_PER_MINUTE = 30;

    public const UPLOAD_SUBMIT_PER_HOUR = 300;

    /** "Delete all not submitted" and discarding a batch, per account; each call deletes up to 500. */
    public const UPLOAD_DISCARD_PER_MINUTE = 10;

    public static function register(): void
    {
        RateLimiter::for('upload-submit', fn (Request $request): array => [
            Limit::perMinute(self::UPLOAD_SUBMIT_PER_MINUTE)->by('upload-submit:minute:'.self::subject($request)),
            Limit::perHour(self::UPLOAD_SUBMIT_PER_HOUR)->by('upload-submit:hour:'.self::subject($request)),
        ]);
        RateLimiter::for('upload-discard', fn (Request $request): Limit => Limit::perMinute(self::UPLOAD_DISCARD_PER_MINUTE)
            ->by('upload-discard:'.self::subject($request)));

        foreach (self::ADMIN_DERIVATIVE_PER_MINUTE as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute($perMinute)->by($name.':'.($request->user() !== null
                ? 'user:'.$request->user()->getAuthIdentifier()
                : 'ip:'.$request->ip())));
        }

        // The backstop on every web route (bootstrap/app.php): a write with no
        // limiter of its own still cannot be repeated without bound. Its bucket
        // is separate from every route's own limiter, and it is generous so no
        // ordinary session reaches it; uploads retry a 429. Reads are not counted.
        RateLimiter::for('web-writes', function (Request $request): Limit {
            if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                return Limit::none();
            }

            $user = $request->user();

            return Limit::perMinute(self::WEB_WRITES_PER_MINUTE)->by($user !== null
                ? 'user:'.$user->getAuthIdentifier()
                : 'ip:'.$request->ip());
        });

        // The admin review queue: its list fans out background storage
        // lookups (MediaProcessingRefresh also caps the jobs it dispatches
        // across all administrators), and its polls follow them.
        RateLimiter::for('admin-media-review', function (Request $request): Limit {
            $user = $request->user();

            $key = 'admin-media-review:'.($user !== null
                ? 'user:'.$user->getAuthIdentifier()
                : 'ip:'.$request->ip());

            return Limit::perMinute(self::ADMIN_MEDIA_REVIEW_PER_MINUTE)->by($key)
                ->response(function (Request $request, array $headers) use ($key, $user) {
                    // Logged once a minute per administrator: hit often, the
                    // limit is too low for how the queue is used.
                    if (Cache::add($key.':throttle-logged', true, 60)) {
                        Log::warning('Admin media review rate limit reached', [
                            'user_id' => $user?->getAuthIdentifier(),
                            'path' => $request->path(),
                            'per_minute' => self::ADMIN_MEDIA_REVIEW_PER_MINUTE,
                        ]);
                    }

                    return response()->json(['message' => 'Too Many Attempts.'], 429, $headers);
                });
        });
    }

    private static function subject(Request $request): string
    {
        return $request->user() !== null
            ? 'user:'.$request->user()->getAuthIdentifier()
            : 'ip:'.$request->ip();
    }
}
