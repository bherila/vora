<?php

namespace App\Support;

use App\Enums\UploadDestinationKind;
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
     * Admin → Media processing, per administrator: its polls (one every eight
     * seconds for each open tab) and photo pages, and "Try again", which
     * deletes an object and wakes the transcoder.
     */
    public const ADMIN_MEDIA_PROCESSING_PER_MINUTE = [
        'admin-media-processing' => 120,
        'admin-transcode-retry' => 30,
    ];

    /**
     * Private reserves (POST /api/uploads) and selection checks (POST
     * /api/uploads/duplicates) per account and destination kind, each kind in
     * its own bucket so a large event upload does not hold up a Library one.
     * Keyed by the kind only, never the destination's ulid, so naming many
     * events cannot multiply the budget.
     */
    public const UPLOAD_RESERVE_PER_MINUTE = 120;

    public const UPLOAD_DUPLICATES_PER_MINUTE = 60;

    /**
     * The pre-Submit event and Library upload routes (POST
     * /api/events/{event}/uploads, POST /api/library/uploads), kept for one
     * release for cached clients and the service worker, per account. Each has
     * its own bucket rather than relying on the web-writes backstop.
     */
    public const LEGACY_UPLOAD_RESERVE_PER_MINUTE = 120;

    /**
     * Submit (POST /api/uploads/commit), per account: each call sends up to
     * 100 files and may announce them to followers, so a batch of a few
     * thousand fits while a script cannot fan out notifications.
     */
    public const UPLOAD_SUBMIT_PER_MINUTE = 30;

    public const UPLOAD_SUBMIT_PER_HOUR = 300;

    /**
     * Saves on Admin → Features (PUT /api/admin/features), per administrator.
     * Each save rewrites the site's features for everyone and adds an audit
     * row, so a handful a minute is plenty for a person and bounds a script.
     */
    public const ADMIN_SITE_FEATURES_PER_MINUTE = 10;

    /** Allowing a purged identity to sign in again (Admin → Users). */
    public const ADMIN_REFUSED_SIGN_INS_PER_MINUTE = 10;

    /**
     * "Issue to all users" on Admin → Invites & signups (POST
     * /api/admin/invites/issue), per administrator. Each call gives invites
     * to every eligible account and, under the provider's invite rules,
     * queues one identity provider change per account, so a few an hour is
     * enough for a person and bounds a mistake or a script.
     */
    public const ADMIN_INVITES_ISSUE_ALL_PER_HOUR = 3;

    /**
     * Issuing invites to one person (POST /api/admin/users/{user}/invites),
     * per administrator. Under the provider's invite rules each call is a
     * request to the identity provider, which limits this application too.
     */
    public const ADMIN_USER_INVITES_PER_MINUTE = 20;

    /** Closing an appeal with the sanction kept (POST /api/admin/users/{user}/appeal/uphold), per administrator. */
    public const ADMIN_APPEAL_REVIEWS_PER_MINUTE = 30;

    /**
     * Sending an appeal (POST /api/account/appeal), per account. Each one opens
     * the appeal again and voids a review in progress, so a person can add to
     * theirs but cannot keep an administrator from ever closing it.
     */
    public const APPEALS_PER_HOUR = 10;

    /** "Delete all not submitted" and discarding a batch, per account; each call deletes up to 500. */
    public const UPLOAD_DISCARD_PER_MINUTE = 10;

    /**
     * Interrupted-upload reminders, per account. The page reports each batch
     * at most once a minute plus each state change, so a few tabs stay well
     * inside the signal budget. Turning reminders on or off is a click.
     */
    public const UPLOAD_REMINDER_SIGNALS_PER_MINUTE = 30;

    public const UPLOAD_REMINDER_OPT_IN_PER_MINUTE = 10;

    /**
     * Adding a guest to an Event by email address (POST
     * /api/events/{event}/guests), per account. A success tells a host that
     * the address has an account here, so the hourly limit keeps it from being
     * used to try a long list; it still fits adding a wedding's guests by hand.
     */
    public const EVENT_GUEST_ADDS_PER_MINUTE = 20;

    public const EVENT_GUEST_ADDS_PER_HOUR = 200;

    public static function register(): void
    {
        RateLimiter::for('event-guest-adds', fn (Request $request): array => [
            Limit::perMinute(self::EVENT_GUEST_ADDS_PER_MINUTE)->by('event-guest-adds:minute:'.self::subject($request)),
            Limit::perHour(self::EVENT_GUEST_ADDS_PER_HOUR)->by('event-guest-adds:hour:'.self::subject($request)),
        ]);
        RateLimiter::for('upload-agent-ip', fn (Request $request): Limit => Limit::perMinute(120)->by('upload-agent-ip:'.$request->ip()));
        foreach (['upload-agent' => 60, 'upload-agent-connect' => 5, 'upload-agent-revoke' => 10, 'upload-agent-review' => 30, 'agent-photo-apply' => 90] as $name => $limit) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute($limit)->by($name.':'.self::subject($request)));
        }

        RateLimiter::for('upload-submit', fn (Request $request): array => [
            Limit::perMinute(self::UPLOAD_SUBMIT_PER_MINUTE)->by('upload-submit:minute:'.self::subject($request)),
            Limit::perHour(self::UPLOAD_SUBMIT_PER_HOUR)->by('upload-submit:hour:'.self::subject($request)),
        ]);
        RateLimiter::for('upload-discard', fn (Request $request): Limit => Limit::perMinute(self::UPLOAD_DISCARD_PER_MINUTE)
            ->by('upload-discard:'.self::subject($request)));
        RateLimiter::for('upload-reminder-signal', fn (Request $request): Limit => Limit::perMinute(self::UPLOAD_REMINDER_SIGNALS_PER_MINUTE)
            ->by('upload-reminder-signal:'.self::subject($request)));
        RateLimiter::for('upload-reminder-opt-in', fn (Request $request): Limit => Limit::perMinute(self::UPLOAD_REMINDER_OPT_IN_PER_MINUTE)
            ->by('upload-reminder-opt-in:'.self::subject($request)));
        RateLimiter::for('upload-reserve', fn (Request $request): Limit => Limit::perMinute(self::UPLOAD_RESERVE_PER_MINUTE)
            ->by('upload-reserve:'.self::subject($request).':'.self::uploadDestinationKind($request)));
        RateLimiter::for('upload-duplicates', fn (Request $request): Limit => Limit::perMinute(self::UPLOAD_DUPLICATES_PER_MINUTE)
            ->by('upload-duplicates:'.self::subject($request).':'.self::uploadDestinationKind($request)));
        foreach (['event-upload-reserve', 'library-upload-reserve'] as $name) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute(self::LEGACY_UPLOAD_RESERVE_PER_MINUTE)
                ->by($name.':'.self::subject($request)));
        }

        RateLimiter::for('admin-site-features', fn (Request $request): Limit => Limit::perMinute(self::ADMIN_SITE_FEATURES_PER_MINUTE)
            ->by('admin-site-features:'.self::subject($request)));
        RateLimiter::for('admin-refused-sign-ins', fn (Request $request): Limit => Limit::perMinute(self::ADMIN_REFUSED_SIGN_INS_PER_MINUTE)
            ->by('admin-refused-sign-ins:'.self::subject($request)));
        RateLimiter::for('admin-invites-issue-all', fn (Request $request): Limit => Limit::perHour(self::ADMIN_INVITES_ISSUE_ALL_PER_HOUR)
            ->by('admin-invites-issue-all:'.self::subject($request))
            ->response(fn (Request $request, array $headers) => response()->json([
                'success' => false,
                'message' => trans_choice('Invites can be issued to everyone once an hour. Try again later.|Invites can be issued to everyone :count times an hour. Try again later.', self::ADMIN_INVITES_ISSUE_ALL_PER_HOUR),
            ], 429, $headers)));
        RateLimiter::for('admin-user-invites', fn (Request $request): Limit => Limit::perMinute(self::ADMIN_USER_INVITES_PER_MINUTE)
            ->by('admin-user-invites:'.self::subject($request)));

        RateLimiter::for('admin-appeal-reviews', fn (Request $request): Limit => Limit::perMinute(self::ADMIN_APPEAL_REVIEWS_PER_MINUTE)
            ->by('admin-appeal-reviews:'.self::subject($request)));
        RateLimiter::for('account-appeal', fn (Request $request): Limit => Limit::perHour(self::APPEALS_PER_HOUR)
            ->by('account-appeal:'.self::subject($request))
            ->response(fn (Request $request, array $headers) => response()->json([
                'success' => false,
                'message' => __('You have changed your appeal several times. Try again later.'),
            ], 429, $headers)));

        foreach (self::ADMIN_DERIVATIVE_PER_MINUTE as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute($perMinute)->by($name.':'.($request->user() !== null
                ? 'user:'.$request->user()->getAuthIdentifier()
                : 'ip:'.$request->ip())));
        }

        foreach (self::ADMIN_MEDIA_PROCESSING_PER_MINUTE as $name => $perMinute) {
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

                    return response()->json(['message' => __('Too Many Attempts.')], 429, $headers);
                });
        });
    }

    /**
     * The request's `destination.kind` when it is one of the destination
     * kinds; anything else (missing, misspelled, not a string) shares one
     * fixed bucket, so made-up kinds cannot open new ones.
     */
    public static function uploadDestinationKind(Request $request): string
    {
        $kind = $request->input('destination.kind');

        return is_string($kind) && UploadDestinationKind::tryFrom($kind) !== null ? $kind : 'other';
    }

    private static function subject(Request $request): string
    {
        return $request->user() !== null
            ? 'user:'.$request->user()->getAuthIdentifier()
            : 'ip:'.$request->ip();
    }
}
