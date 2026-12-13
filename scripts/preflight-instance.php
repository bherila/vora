<?php

use App\Services\Auth\SignIn;
use App\Support\UtcUpgrade;
use Dotenv\Dotenv;
use Illuminate\Support\Env;

// Use the incoming release's dependencies and configuration, without booting
// Laravel, connecting to a database or writing an active configuration cache.
//
//   preflight-instance.php <target> <profile> [<sign-in>]
//
// With <sign-in> (provider or embedded), the target's sign-in mode must be that
// one, and an embedded provider's signing keys must already be in place: they
// are created once by an operator, never by a release.
require dirname(__DIR__).'/vendor/autoload.php';

$target = $argv[1] ?? '';
$expectedProfile = $argv[2] ?? '';
$expectedSignIn = $argv[3] ?? null;
if (! is_file($target.'/.env') || ! in_array($expectedProfile, ['vora', 'event'], true)
    || ($expectedSignIn !== null && ! in_array($expectedSignIn, SignIn::MODES, true))) {
    fwrite(STDERR, "The target needs an environment file, a supported deployment profile and, if given, a supported sign-in mode.\n");
    exit(1);
}

try {
    Dotenv::create(Env::getRepository(), $target)->load();
    $auth = require dirname(__DIR__).'/config/auth.php';
    $instance = require dirname(__DIR__).'/config/instance.php';
} catch (Throwable) {
    // A dotenv exception can quote a secret-bearing input line.
    fwrite(STDERR, "The target environment or incoming configuration cannot be read. Live files were not changed.\n");
    exit(1);
}

if (! in_array($auth['sign_in'] ?? null, SignIn::MODES, true)) {
    fwrite(STDERR, "AUTH_SIGN_IN must be provider or embedded before this release can be published. Live files were not changed.\n");
    exit(1);
}

if (($instance['profile'] ?? null) !== $expectedProfile) {
    fwrite(STDERR, "The target profile does not match the release environment. Live files were not changed.\n");
    exit(1);
}

if ($expectedSignIn !== null && $auth['sign_in'] !== $expectedSignIn) {
    fwrite(STDERR, "AUTH_SIGN_IN does not match the release environment's sign-in mode. Live files were not changed.\n");
    exit(1);
}

if ($expectedSignIn === SignIn::EMBEDDED) {
    // The provider signs tokens with Passport's key pair from this directory
    // (auth-manager's own default when unset). Only metadata is inspected, and
    // no path is printed: the directory usually lies outside the application.
    $keys = (string) Env::get('AUTH_MANAGER_EMBEDDED_KEYS_PATH', '');
    if ($keys === '') {
        $keys = $target.'/storage/app/private/auth-manager/oauth';
    }
    if (! str_starts_with($keys, '/')) {
        fwrite(STDERR, "AUTH_MANAGER_EMBEDDED_KEYS_PATH must be an absolute path. Live files were not changed.\n");
        exit(1);
    }
    foreach (['private', 'public'] as $type) {
        // Passport uses key material from the environment instead of the file when it is set.
        if ((string) Env::get('PASSPORT_'.strtoupper($type).'_KEY', '') !== '') {
            continue;
        }
        $file = rtrim($keys, '/').'/oauth-'.$type.'.key';
        if (! is_file($file) || ! is_readable($file)) {
            fwrite(STDERR, "The embedded identity provider's {$type} signing key is missing or unreadable. Live files were not changed.\n");
            exit(1);
        }
        $permissions = fileperms($file);
        if ($type === 'private' && ($permissions === false || ($permissions & 0o077) !== 0)) {
            fwrite(STDERR, "The embedded identity provider's private signing key must have owner-only permissions (0600 or 0400). Live files were not changed.\n");
            exit(1);
        }
    }
}

try {
    $utcReady = UtcUpgrade::ready($target);
} catch (Throwable) {
    // Never expose cached configuration, a database URL or a parser error.
    $utcReady = false;
}
if (! $utcReady) {
    fwrite(STDERR, "Check the database UTC transition before publication. See docs/utc-upgrades.md. Live files were not changed.\n");
    exit(1);
}

fwrite(STDOUT, "Incoming sign-in and instance configuration accepted.\n");
