<?php

use App\Enums\Audience;
use App\Models\User;
use App\Services\Auth\SignIn;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\PassportClient;
use BWH\AuthManager\Models\User as ProviderUser;
use BWH\AuthManager\Services\OAuthClientGrantService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('staging') || env('LOCAL_STAGING_ENABLED') !== '1'
    || ($argv[1] ?? null) !== '--allow-disposable-accounts'
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== '/var/lib/vora-staging/database.sqlite') {
    fwrite(STDERR, "Refusing to seed outside explicitly enabled local staging SQLite.\n");
    exit(1);
}
if (SignIn::mode() !== SignIn::EMBEDDED) {
    fwrite(STDERR, "Refusing to seed: the local staging stack signs in through the embedded provider (AUTH_SIGN_IN=embedded).\n");
    exit(1);
}
if (User::withTrashed()->exists()) {
    fwrite(STDERR, "Refusing to seed a database that already contains accounts.\n");
    exit(1);
}

// The disposable client Compose names: vora's own relying-party settings, read
// before entering the provider's context.
$clientId = (string) config('bherila-auth.oauth_client.client_id');
$clientSecret = (string) config('bherila-auth.oauth_client.client_secret');
$callback = (string) config('bherila-auth.oauth_client.redirect_uri');
$providerName = (string) config('bherila-auth.oauth_client.provider');
if (! Str::isUuid($clientId) || $clientSecret === '' || $callback === '' || $providerName === '') {
    fwrite(STDERR, "Refusing to seed: set the disposable OAUTH_CLIENT_ID (a UUID), OAUTH_CLIENT_SECRET and OAUTH_PROVIDER.\n");
    exit(1);
}

$roles = ['admin', 'uploader', 'recipient', 'outsider'];
$password = 'Local-Staging-Only-2026!';

// The provider's side, as an operator sets it up: vora's confidential
// authorization-code client, and a person per role granted that client. The
// provider keeps the password and mails the sign-in code; vora holds neither.
$subjects = $app->make(EmbeddedContext::class)->run(function () use ($roles, $password, $clientId, $clientSecret, $callback): ?array {
    if (ProviderUser::withTrashed()->exists() || PassportClient::query()->exists()) {
        return null;
    }

    $client = new PassportClient;
    $client->forceFill([
        'id' => $clientId,
        'name' => 'Vora Local Staging',
        'secret' => $clientSecret,
        'provider' => null,
        'redirect_uris' => [$callback],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'revoked' => false,
    ])->save();

    $subjects = [];
    foreach ($roles as $role) {
        $person = new ProviderUser;
        $person->forceFill([
            'name' => ucfirst($role).' Local Staging',
            'email' => $role.'@staging.invalid',
            'password' => $password,
            'email_verified_at' => now(),
            // The administrator also administers the provider directory, so the
            // acceptance journey can add a person there as an operator would.
            'user_role' => $role === 'admin' ? 'admin' : 'user',
        ])->save();
        app(OAuthClientGrantService::class)->grant((string) $person->getKey(), $clientId);
        $subjects[$role] = $person->providerSubject();
    }

    return $subjects;
});
if ($subjects === null) {
    fwrite(STDERR, "Refusing to seed a provider directory that already contains people or clients.\n");
    exit(1);
}

foreach ($roles as $role) {
    $user = new User;
    $user->forceFill([
        'name' => ucfirst($role).' Local Staging',
        'display_name' => ucfirst($role).' Local Staging',
        'email' => $role.'@staging.invalid',
        'email_verified_at' => now(),
        'approved_at' => now(),
        // The provider owns credentials; like a provider-created account, this one is never used.
        'password' => Str::random(64),
        'oauth_provider' => $providerName,
        'oauth_subject' => $subjects[$role],
        'birth_date' => '1990-01-01',
        'gender' => 'other',
        'user_type' => 'human',
        'profile_audience' => Audience::Everyone,
        'is_admin' => $role === 'admin',
        'library_enabled' => true,
    ])->save();
}
fwrite(STDOUT, "Created four disposable provider identities and their bound local staging accounts. Sign-in asks for the password, then an emailed code.\n");
