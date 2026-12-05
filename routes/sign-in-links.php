<?php

use BWH\Auth\SignInLinks\SignInLinks;
use Illuminate\Support\Facades\Route;

/*
| Break-glass sign-in links (php artisan bherila-auth:sign-in-link). The package
| registers its routes alongside its credential routes, which embedded mode turns
| off because the mounted provider owns credentials. Register the same routes here
| then, so a link works in both modes at the address the command prints.
*/
if (! config('bherila-auth.routes.enabled', true) && SignInLinks::enabled()) {
    Route::prefix((string) config('bherila-auth.routes.prefix', 'api'))
        ->group(base_path('vendor/bherila/auth-laravel/routes/sign-in-links.php'));
}
