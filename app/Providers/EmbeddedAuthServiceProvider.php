<?php

namespace App\Providers;

use App\Enums\SitePreference;
use App\Services\Auth\SignIn;
use App\Support\SiteFeatures;
use BWH\AuthManager\Providers\EmbeddedServiceProvider;
use BWH\AuthManager\Support\Mount;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The installed provider stays inert until an operator selects embedded sign-in. */
class EmbeddedAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('auth.sign_in') === SignIn::EMBEDDED) {
            $this->app->register(EmbeddedServiceProvider::class);

            // SQLite index names are database-wide. The provider's users table
            // must not reuse names such as users_email_unique from Vora's table.
            // MariaDB indexes are table-scoped, and prefixing its longer names
            // would exceed its 64-character identifier limit.
            config(['database.connections.auth-manager.prefix_indexes' => config('database.connections.auth-manager.driver') === 'sqlite']);
        }
    }

    /**
     * The provider's own pages use the color saved on Admin → Appearance. It is
     * read once the route is known but before the route's middleware switches to
     * the provider's configuration and database, where vora's settings are not.
     */
    public function boot(): void
    {
        if (config('auth.sign_in') !== SignIn::EMBEDDED) {
            return;
        }

        Route::matched(function (RouteMatched $event): void {
            if (in_array(Mount::EMBEDDED_WEB, $event->route->middleware(), true)) {
                config(['auth-manager-embedded.overlay.branding.accent' => $this->app->make(SiteFeatures::class)->preference(SitePreference::Accent)]);
            }
        });
    }
}
