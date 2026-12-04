<?php

use App\Services\Auth\SignIn;
use Dotenv\Dotenv;
use Illuminate\Support\Env;

// Use the incoming release's dependencies and configuration, without booting
// Laravel, connecting to a database or writing an active configuration cache.
require dirname(__DIR__).'/vendor/autoload.php';

$target = $argv[1] ?? '';
$expectedProfile = $argv[2] ?? '';
if (! is_file($target.'/.env') || ! in_array($expectedProfile, ['vora', 'event'], true)) {
    fwrite(STDERR, "The target needs an environment file and a supported deployment profile.\n");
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

fwrite(STDOUT, "Incoming sign-in and instance configuration accepted.\n");
