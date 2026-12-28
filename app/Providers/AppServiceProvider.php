<?php

namespace App\Providers;

use App\Database\Connectors\UnicodeSQLiteConnector;
use App\Enums\MediaPurpose;
use App\Events\ContentPrivacySynced;
use App\Listeners\ForgetUploadRemindersOnLogout;
use App\Listeners\UpdateLastLoginDate;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\RefusedSignIn;
use App\Models\StaticPage;
use App\Models\Story;
use App\Models\StoryAuthor;
use App\Models\User;
use App\Models\VideoMoment;
use App\Observers\ContentAnnouncementObserver;
use App\Observers\StoryAuthorAnnouncementObserver;
use App\Policies\CharacterPolicy;
use App\Policies\MediaPolicy;
use App\Policies\StoryPolicy;
use App\Services\Auth\DelegatedApplicationAccess;
use App\Services\Auth\ProviderIdentityDeletion;
use App\Services\Auth\ProviderInviteRules;
use App\Services\Auth\SignIn;
use App\Services\Auth\VoraAuthUserPolicy;
use App\Services\Events\EventAccess;
use App\Services\Moderation\RestrictionGate;
use App\Services\Post\AnnouncementPostService;
use App\Services\Privacy\ViewAsContext;
use App\Support\LogRetention;
use App\Support\RateLimits;
use App\Support\SiteFeatures;
use Aws\Sns\MessageValidator;
use BWH\Auth\Console\AnonymizeAuthAuditLogCommand;
use BWH\Auth\Console\PruneAuthAuditLogCommand;
use BWH\Auth\Contracts\AuthUserPolicy;
use BWH\Auth\OAuth\DelegatedAccess\ApplicationAccessAdapter;
use BWH\Auth\OAuth\Lifecycle\IdentityRebound;
use BWH\Auth\OAuth\Lifecycle\IdentityTombstoneHandler;
use BWH\Auth\OAuth\Login\AccountNotProvisioned;
use BWH\AuthManager\Console\Commands\PruneAuditLog;
use BWH\AuthManager\Embedded\EmbeddedContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Spatie\Csp\AddCspHeaders;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind('db.connector.sqlite', UnicodeSQLiteConnector::class);
        // App-specific auth policy consumed by the bherila/auth-laravel package.
        $this->app->bind(AuthUserPolicy::class, VoraAuthUserPolicy::class);
        // Remembers the provider's allowances for the rest of the request.
        $this->app->scoped(ProviderInviteRules::class);

        // Guard the package handlers themselves. A scheduled or manual invocation can start
        // after a hold was placed, even if the scheduler saw no holds when it checked.
        foreach ([PruneAuthAuditLogCommand::class, AnonymizeAuthAuditLogCommand::class] as $command) {
            $this->app->bindMethod([$command, 'handle'], LogRetention::runAuditCleanup(...));
        }
        $this->app->bindMethod([PruneAuditLog::class, 'handle'], LogRetention::runProviderAuditCleanup(...));

        // Deletions at the identity provider (provider sign-in; see routes/console.php).
        $this->app->bind(IdentityTombstoneHandler::class, ProviderIdentityDeletion::class);
        $this->app->bind(ApplicationAccessAdapter::class, DelegatedApplicationAccess::class);
        $this->app->scoped(ViewAsContext::class);
        $this->app->scoped(RestrictionGate::class);
        // Read once per request or queued job; the queue worker forgets it
        // between jobs, so long-running workers follow saved changes.
        $this->app->scoped(SiteFeatures::class);
        // Submit and both announcement observers share only this request's drafts.
        $this->app->scoped(AnnouncementPostService::class);
        // SNS signing certificates for SES delivery reports. The validator checks
        // the certificate URL is an amazonaws.com .pem before this fetch runs.
        $this->app->bind(MessageValidator::class, fn (): MessageValidator => self::snsMessageValidator());
    }

    /** The production SNS validator: certificates fetched over HTTPS and cached for a day. */
    public static function snsMessageValidator(): MessageValidator
    {
        return new MessageValidator(
            fn (string $url): string => Cache::remember('sns-signing-cert:'.sha1($url), now()->addDay(), fn (): string => Http::timeout(10)->get($url)->throw()->body()),
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // An installation without a supported AUTH_SIGN_IN serves nothing rather
        // than guessing how people sign in. Console commands stay usable so the
        // operator can fix the configuration and rebuild its cache.
        if (! $this->app->runningInConsole()) {
            SignIn::mode();
        }

        // Text that pages for members need not load: the admin pages' and the server's own.
        $this->loadJsonTranslationsFrom(lang_path('admin'));
        $this->loadJsonTranslationsFrom(lang_path('server'));

        RateLimits::register();
        // The auth package registers its routes during boot; harden them after.

        // Keep last_login_at fresh on each login.
        Event::listen(Login::class, UpdateLastLoginDate::class);
        Event::listen(Logout::class, ForgetUploadRemindersOnLogout::class);
        // A merge at the provider must not move a remaining account onto an identity whose account an
        // administrator purged. Thrown inside the move's transaction, at sign-in and in the scheduled job.
        Event::listen(IdentityRebound::class, function (IdentityRebound $moved): void {
            if (RefusedSignIn::refuses($moved->provider, $moved->subject)) {
                throw new AccountNotProvisioned($moved->provider);
            }
        });
        Event::listen(ContentPrivacySynced::class, function (ContentPrivacySynced $event): void {
            resolve(AnnouncementPostService::class)->synchronize($event->content);
        });
        Media::observe(ContentAnnouncementObserver::class);
        Story::observe(ContentAnnouncementObserver::class);
        StoryAuthor::observe(StoryAuthorAnnouncementObserver::class);

        // Admin gate — admin flag plus the full login access model (approved and not
        // disabled). Used by admin routes and the package's audit-log endpoints
        // (see config/bherila-auth.php audit.admin_ability), including JSON endpoints
        // that do not otherwise pass the `approved` middleware, so a pending or
        // disabled admin must not slip through here.
        Gate::define('admin-only', fn ($user): bool => $user instanceof User && $user->isAdmin() && $user->isApproved() && $user->canLogin());

        // Runs one Event: an administrator or one of its hosts. The {event}
        // binding has already answered 404 for an Event the account cannot see.
        Gate::define('manage-event', fn ($user, ?\App\Models\Event $event): bool => $user instanceof User
            && $user->canLogin() && app(EventAccess::class)->canManage($user, $event));

        Gate::policy(Character::class, CharacterPolicy::class);
        Gate::policy(Media::class, MediaPolicy::class);
        Gate::policy(Story::class, StoryPolicy::class);

        // Resolve {media} bindings ourselves so a missing row returns the same
        // generic 404 body as an existing-but-hidden one (MediaController normalises
        // the hidden case to abort(404, 'Not found.')). Implicit binding would emit
        // Laravel's ModelNotFoundException message naming the model and id, which
        // re-opens the existence oracle the MediaPolicy closes.
        Route::bind('media', fn (string $value, RoutingRoute $route): Media => ($route->allowsTrashedBindings() ? Media::withTrashed() : Media::query())->when(! in_array($route->uri(), ['api/media/{media}/complete', 'api/media/{media}/cancel-upload', 'api/media/{media}/multipart/init', 'api/media/{media}/multipart/parts', 'api/media/{media}/multipart/abort', 'api/media/{media}/multipart/complete'], true), fn ($query) => $query->where('purpose', '!=', MediaPurpose::Chat->value))->find($value) ?? abort(404, __('Not found.')));

        // Same generic 404 for Story/Post/Comment numeric routes. Their controllers
        // normalise the hidden case to abort(404) via authorizeOr404(), so a missing
        // row must answer identically — otherwise Laravel's implicit binding names the
        // model and id, re-opening the existence oracle the policies close.
        Route::bind('story', fn (string $value): Story => Story::find($value) ?? abort(404, __('Not found.')));
        Route::bind('post', fn (string $value): Post => Post::find($value) ?? abort(404, __('Not found.')));
        Route::bind('comment', fn (string $value): PostComment => PostComment::find($value) ?? abort(404, __('Not found.')));
        Route::bind('character', fn (string $value): Character => Character::find($value) ?? abort(404, __('Not found.')));

        // Stable aliases for polymorphic story "involves" tags, so the database
        // stores short type keys instead of fully-qualified class names.
        Relation::morphMap([
            'user' => User::class,
            'character' => Character::class,
            'chat_message' => ChatMessage::class,
            'video_moment' => VideoMoment::class,
        ]);

        View::composer('layouts.app', function ($view): void {
            // The provider has its own view with this name and its own database.
            if (SignIn::mode() === SignIn::EMBEDDED && app(EmbeddedContext::class)->active()) {
                return;
            }

            // Privacy/Terms are required links and always present. Database footer
            // pages are merged in by slug: a stored privacy/terms row overrides the
            // default entry, and any other footer page is appended — so adding a
            // custom footer link never drops the legal links.
            $footerPages = collect([
                'privacy' => ['label' => __('Privacy'), 'url' => route('privacy'), 'sort_order' => 10],
                'terms' => ['label' => __('Terms'), 'url' => route('terms'), 'sort_order' => 20],
            ]);

            if (Schema::hasTable('static_pages')) {
                // Drop a default legal link whose row exists but is unpublished:
                // StaticPageController::show() 404s that slug, so an unconditional
                // footer link would point at a 404. (A published-but-not-in-footer
                // legal row still renders, so its default link is kept.)
                StaticPage::query()
                    ->whereIn('slug', ['privacy', 'terms'])
                    ->where('is_published', false)
                    ->pluck('slug')
                    ->each(fn (string $slug) => $footerPages->forget($slug));

                StaticPage::query()
                    ->where('is_published', true)
                    ->where('show_in_footer', true)
                    ->orderBy('sort_order')
                    ->orderBy('title')
                    ->get()
                    ->each(function (StaticPage $page) use ($footerPages): void {
                        $footerPages[$page->slug] = [
                            'label' => $page->footer_label ?: $page->title,
                            'url' => in_array($page->slug, ['privacy', 'terms'], true) ? route($page->slug) : route('pages.show', $page->slug),
                            'sort_order' => $page->sort_order,
                        ];
                    });
            }

            $footerPages = $footerPages
                ->sortBy('sort_order')
                ->map(fn (array $page): array => ['label' => $page['label'], 'url' => $page['url']])
                ->values();

            $view->with('footerPages', $footerPages);
        });

        // Register the Spatie CSP middleware globally if the HTTP kernel is available.
        if ($this->app->bound(Kernel::class)) {
            $this->app->make(Kernel::class)
                ->pushMiddleware(AddCspHeaders::class);
        }

        // Laravel has no Brevo transport; MAIL_MAILER=brevo (or hybrid) sends
        // through Brevo's API via the Symfony bridge, keyed by MAILER_DSN.
        Mail::extend('brevo', fn (): TransportInterface => (new BrevoTransportFactory)->create(
            Dsn::fromString((string) config('services.brevo.dsn'))
        ));
    }
}
