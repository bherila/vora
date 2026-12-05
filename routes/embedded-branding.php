<?php

use App\Http\Controllers\Auth\EmbeddedBrandingController;
use App\Services\Auth\SignIn;
use Illuminate\Support\Facades\Route;

/*
| The embedded identity provider's sign-in pages load this stylesheet
| (config/auth-manager-embedded.php, branding), so they match vora instead of
| the provider's default theme.
*/
if (config('auth.sign_in') === SignIn::EMBEDDED) {
    Route::get(
        trim((string) config('auth-manager-embedded.prefix', 'auth'), '/').'/'.EmbeddedBrandingController::PATH,
        EmbeddedBrandingController::class,
    )->name('embedded-auth.branding');
}
