<?php

use App\Models\User;
use App\Services\Auth\ProviderAccounts;
use App\Support\LogRetention;

// The identity provider owns passwords, passkeys and recovery, so the
// package's local credential endpoints are never registered. Break-glass access is
// a single-use link an operator issues on the application host (sign_in_links;
// routes/sign-in-links.php registers its routes in embedded mode).
$embedded = env('AUTH_SIGN_IN') === 'embedded';

$providerUrl = env('OAUTH_PROVIDER_URL', $embedded
    ? rtrim((string) env('APP_URL'), '/').'/'.trim((string) env('AUTH_MANAGER_EMBEDDED_PREFIX', 'auth'), '/')
    : '');

return [
    // Only the resource discovery helpers. Auth Manager owns consent and signing.
    'oauth_server' => [
        'enabled' => false,
        'issuer' => env('OAUTH_PROVIDER_ISSUER') ?: $providerUrl,
        'resource' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/mcp/uploads',
        'scopes' => ['mcp:use'],
        'cors' => ['allowed_origins' => ['*']],
    ],
    'upload_agent' => [
        'enabled' => (bool) env('UPLOAD_AGENT_OAUTH', false),
        'public_keys' => env('UPLOAD_AGENT_JWKS_FILE'),
        'revoked' => array_values(array_filter(array_map('trim', explode(',', (string) env('UPLOAD_AGENT_REVOKED_KIDS', ''))))),
    ],

    'routes' => [
        // Credential routes only: audit endpoints are registered independently
        // through audit.routes_enabled below, including in embedded mode.
        'enabled' => ! $embedded,
        'prefix' => 'api',
        'middleware' => ['web'],
        'passkeys' => false,
        'password_resets' => false,
        'change_password' => false,
        'confirm_password' => false,
        'two_factor' => false,
    ],

    // Provider sign-in (both modes). OAUTH_PROVIDER names the provider
    // in every account binding: choose it once per provider and never change it.
    'oauth_client' => [
        'provider' => env('OAUTH_PROVIDER', 'identity'),
        'base_url' => $providerUrl,
        'client_id' => env('OAUTH_CLIENT_ID'),
        'client_secret' => env('OAUTH_CLIENT_SECRET'),
        'redirect_uri' => env('OAUTH_REDIRECT_URI', rtrim((string) env('APP_URL'), '/').'/oauth/callback'),
        'scope' => env('OAUTH_SCOPE', 'identity:read'),
        'authorize_path' => '/oauth/authorize',
        'token_path' => '/oauth/token',
        'identity_path' => '/api/oauth/user',
        'end_session_path' => '/oauth/end-session',
        'application_launcher_path' => '/applications',
        // The provider's exact issuer (defaults to base_url). Set
        // OAUTH_AUTHORIZATION_RESPONSE_ISS=required once the provider sends RFC 9207 `iss`.
        'issuer' => env('OAUTH_PROVIDER_ISSUER'),
        'authorization_response_iss' => env('OAUTH_AUTHORIZATION_RESPONSE_ISS', 'when_present'),
        'pending_flow_ttl' => 1800,
        'pending_flow_cache_store' => env('BHERILA_AUTH_OAUTH_PENDING_FLOW_CACHE_STORE'),
        'metadata_cache_seconds' => 3600,
        'servers' => [],
    ],

    // How a provider identity maps to a local account.
    'oauth_login' => [
        'redirect_denied_to_provider' => true,
        'accounts' => ProviderAccounts::class,
    ],

    // Shared contract v3 transport; all trust inputs are operator-pinned. The
    // application adapter only manages existing bound accounts' admin flags.
    'delegated_access' => [
        'enabled' => env('DELEGATED_ACCESS_ENABLED', false),
        'writes_enabled' => env('DELEGATED_ACCESS_WRITES_ENABLED', false),
        'issuer' => env('DELEGATED_ACCESS_ISSUER', ''),
        'endpoint' => env('DELEGATED_ACCESS_ENDPOINT', ''),
        'application' => env('DELEGATED_ACCESS_APPLICATION', ''),
        'public_keys' => env('DELEGATED_ACCESS_PUBLIC_KEYS', ''),
        'oauth_provider' => env('OAUTH_PROVIDER'),
        'nonce_connection' => env('DELEGATED_ACCESS_NONCE_CONNECTION'),
        'receipt_connection' => env('DELEGATED_ACCESS_RECEIPT_CONNECTION', env('DELEGATED_ACCESS_NONCE_CONNECTION')),
        'path' => '/application-access',
        'per_minute' => 120,
    ],

    // Ends a signed-in session once the provider reports the identity disabled,
    // deleted, reset or no longer granted this application. Enable only after the
    // provider's identity-status endpoint is reachable with this client.
    'provider_identity' => [
        'enabled' => (bool) env('BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED', false),
        'cache_store' => env('BHERILA_AUTH_PROVIDER_IDENTITY_CACHE_STORE'),
        'binding' => [
            'provider_column' => 'oauth_provider',
            'subject_column' => 'oauth_subject',
        ],
        'expired_redirect_route' => 'home',
        'except_routes' => ['logout'],
        'bearer_guard' => 'api',
    ],

    // Invitations people send from this installation through the provider.
    // The provider must enable this installation and pin the public half of
    // the key below; see README.
    'application_invitations' => [
        'issuer' => env('BHERILA_AUTH_INVITATION_ISSUER'),
        'key_id' => env('BHERILA_AUTH_INVITATION_KEY_ID'),
        'private_key_path' => env('BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH'),
        'private_key' => env('BHERILA_AUTH_INVITATION_PRIVATE_KEY'),
        'private_key_passphrase' => env('BHERILA_AUTH_INVITATION_PRIVATE_KEY_PASSPHRASE'),
        'timeout_seconds' => (int) env('BHERILA_AUTH_INVITATION_TIMEOUT_SECONDS', 10),
        'token_cache_store' => env('BHERILA_AUTH_INVITATION_TOKEN_CACHE_STORE'),
    ],

    // Break-glass access while the provider is unreachable: an operator with shell
    // access runs `php artisan bherila-auth:sign-in-link <id or email> --reason=...`
    // and opens the single-use link it prints. Only administrators can spend one
    // (VoraAuthUserPolicy). The session lasts at most session_lifetime_minutes and
    // never touches the provider. Off unless BHERILA_AUTH_SIGN_IN_LINKS_ENABLED.
    'sign_in_links' => [
        'enabled' => (bool) env('BHERILA_AUTH_SIGN_IN_LINKS_ENABLED', false),
        'ttl_minutes' => (int) env('BHERILA_AUTH_SIGN_IN_LINK_TTL_MINUTES', 10),
        'max_ttl_minutes' => (int) env('BHERILA_AUTH_SIGN_IN_LINK_MAX_TTL_MINUTES', 30),
        'session_lifetime_minutes' => env('BHERILA_AUTH_SIGN_IN_LINK_SESSION_LIFETIME_MINUTES', 60),
        'redirect' => env('BHERILA_AUTH_SIGN_IN_LINK_REDIRECT'),
        'guard' => 'web',
        'middleware_group' => 'web',
    ],

    'migrations' => [
        'drop_tables_on_rollback' => false,
    ],

    'audit' => [
        // 'null' discards events (default); 'database' persists them to the audit table.
        'driver' => env('BHERILA_AUTH_AUDIT_DRIVER', 'database'),
        'table' => 'auth_audit_log',
        // Expose the package's read endpoints (own login history + admin list).
        'routes_enabled' => env('BHERILA_AUTH_AUDIT_ROUTES', true),
        // Days to keep sign-in and admin activity. bherila-auth:prune-audit-log deletes older
        // rows daily (routes/console.php), except while any account is under a legal hold.
        // Blank, 0 or anything but a whole number of days keeps every row.
        'retention_days' => LogRetention::days(env('BHERILA_AUTH_AUDIT_RETENTION_DAYS', 365)),
        // Days until email, network address, browser and session are cleared from those rows
        // (bherila-auth:anonymize-audit-log), under the same rules.
        'anonymize_after_days' => LogRetention::days(env('BHERILA_AUTH_AUDIT_ANONYMIZE_AFTER_DAYS', 90)),
        'anonymize_metadata_keys' => ['impersonation.actor_name'],
        // Gate ability required for the cross-user admin endpoint; null disables that route.
        'admin_ability' => env('BHERILA_AUTH_AUDIT_ADMIN_ABILITY', 'admin-only'),
    ],

    'throttle' => [
        // Opt-in brute-force lockout backed by auth_audit_log rows. Disabled by default.
        'enabled' => env('BHERILA_AUTH_THROTTLE_ENABLED', true),
        'max_attempts' => env('BHERILA_AUTH_THROTTLE_MAX_ATTEMPTS', 5),
        'decay_minutes' => env('BHERILA_AUTH_THROTTLE_DECAY_MINUTES', 15),
        // How failed attempts are grouped into a lockout key:
        //   'email'    — per account: count an email's failures across all source IPs
        //   'ip'       — per source: count an IP's failures across all emails
        //   'email_ip' — per account+source pair (most conservative; default)
        // Any other value falls back to 'email_ip'.
        'key' => env('BHERILA_AUTH_THROTTLE_KEY', 'email_ip'),
        'record_blocked' => env('BHERILA_AUTH_THROTTLE_RECORD_BLOCKED', true),
    ],

    'password_resets' => [
        'reset_url' => env('BHERILA_AUTH_PASSWORD_RESET_URL', env('APP_URL', '').'/reset-password/{token}?email={email}'),
        'request_url' => env('BHERILA_AUTH_PASSWORD_REQUEST_URL', '/forgot-password'),
        'redirect_after_reset' => env('BHERILA_AUTH_PASSWORD_RESET_REDIRECT', '/'),
        'mail_subject' => env('BHERILA_AUTH_PASSWORD_RESET_MAIL_SUBJECT', 'Reset your :app password'),
        'notice_subject' => env('BHERILA_AUTH_PASSWORD_NOTICE_MAIL_SUBJECT', 'Your :app password was changed'),
        'verify_email_on_reset' => false,
    ],

    'two_factor' => [
        'table' => 'auth_two_factor_attempts',
        'expires_minutes' => 15,
        'max_wrong_codes' => 5,
        'allow_test_code' => env('BHERILA_AUTH_ALLOW_TEST_2FA_CODE', false),
        'test_code_environments' => ['local', 'testing'],
        'test_code' => '999999',
        'mail_subject' => env('BHERILA_AUTH_TWO_FACTOR_MAIL_SUBJECT', 'Verify your login - :app'),
        'login_url' => env('BHERILA_AUTH_LOGIN_URL', '/login'),
        'session_user_key' => 'bherila_auth_2fa_user_id',
        'session_remember_key' => 'bherila_auth_2fa_remember',
    ],

    'passkeys' => [
        'table' => 'auth_passkeys',
        'require_password_confirmation' => true,
        'rp_name' => env('WEBAUTHN_RP_NAME', env('APP_NAME', 'App')),
        'allowed_origins' => array_filter(array_map('trim', explode(',', env('WEBAUTHN_ALLOWED_ORIGINS', '')))),
        'timeout' => 60000,
        'resident_key' => env('WEBAUTHN_RESIDENT_KEY', 'preferred'),
        'user_verification' => env('WEBAUTHN_USER_VERIFICATION', 'preferred'),
    ],

    'users' => [
        'model' => config('auth.providers.users.model', User::class),
        'name_attribute' => 'name',
        'email_attribute' => 'email',
        'force_change_password_attribute' => null,
    ],
];
