<?php

use App\Http\Middleware\EnsureAgeEligible;
use App\Http\Middleware\EnsureApproved;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsureNotBanned;
use App\Http\Middleware\EnsureNotDeactivated;
use App\Http\Middleware\EnsureNotDisabled;
use App\Http\Middleware\RequireProviderAccount;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\UseAccountLocale;
use App\Support\FrameworkMessages;
use App\Support\InstanceFeatures;
use App\Support\Locales;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Validate the actual folder path, including significant spaces and
        // any control characters that trimming would silently remove.
        $middleware->trimStrings(except: ['source_path']);

        // The language choice is shared with the embedded identity provider.
        $middleware->encryptCookies(except: [Locales::COOKIE]);
        $middleware->append(SetLocale::class);

        $middleware->redirectUsersTo(fn (): string => InstanceFeatures::homePath());

        $middleware->alias([
            'approved' => EnsureApproved::class,
            'module' => EnsureModuleEnabled::class,
        ]);
        // Decide account eligibility before resolving content model bindings;
        // an ineligible viewer must not probe existing versus missing objects.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureAgeEligible::class);
        // A session the identity provider no longer vouches for ends before any
        // account gate sees it; the priority list would otherwise sort the age
        // gate ahead of it.
        $middleware->prependToPriorityList(EnsureAgeEligible::class, RequireProviderAccount::class);

        // A password change or reset ends every other session and remember-me
        // cookie for the account: each session stores the password hash it was
        // signed in with. The session making the change keeps the new hash.
        $middleware->authenticateSessions();

        // Gate self-deactivated accounts to the reactivate page across the whole
        // web surface — including the package auth endpoints (password/passkeys)
        // and the public home page a fresh login would otherwise land them on.
        $middleware->web(append: [
            // Before the gates below, which already answer the person.
            UseAccountLocale::class,
            // First of the gates: a session the identity provider no longer vouches for ends
            // before any account gate or page sees it.
            RequireProviderAccount::class,
            // An admin-disabled account loses its session on any page, not
            // only on the `approved` app area.
            EnsureNotDisabled::class,
            EnsureNotBanned::class,
            EnsureNotDeactivated::class,
            EnsureAgeEligible::class,
            // A backstop limit on writes across the web app, in its own bucket
            // (App\Support\RateLimits). Routes that send mail, notify others or
            // are expensive keep a tighter limiter of their own.
            'throttle:web-writes',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(fn (Response $response): Response => FrameworkMessages::translate($response));
    })->create();
