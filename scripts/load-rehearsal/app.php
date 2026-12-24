<?php

/**
 * Runs this checkout's application for the disposable local target of the load
 * rehearsal (localTarget.mjs), as a web router and as artisan. The application
 * code, routes, middleware and rate limits are unchanged. Two things differ
 * from public/index.php and artisan: it refuses to start outside the
 * rehearsal's own directory, and it never reads the checkout's .env, so a
 * developer's real database, storage or mail settings cannot be used.
 */

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArgvInput;

$root = (string) getenv('VORA_REHEARSAL_ROOT');
$inside = static fn (string $name): bool => str_starts_with((string) getenv($name), $root.'/');
if ($root === '' || ! is_file($root.'/.vora-load-rehearsal') || getenv('APP_ENV') !== 'local'
    || getenv('DB_CONNECTION') !== 'sqlite' || ! $inside('DB_DATABASE') || ! $inside('LARAVEL_STORAGE_PATH')
    || ! $inside('APP_CONFIG_CACHE') || is_file($root.'/.env')) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(503);
    }
    echo "Refusing: this only runs inside the local load rehearsal.\n";
    exit(1);
}

define('LARAVEL_START', microtime(true));
// The scheduler starts its commands through this file too, not through artisan.
define('ARTISAN_BINARY', __FILE__);

require __DIR__.'/../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../bootstrap/app.php';
$app->useEnvironmentPath($root);

if (PHP_SAPI === 'cli') {
    exit($app->handleCommand(new ArgvInput));
}

$app->handleRequest(Request::capture());
