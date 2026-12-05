<?php

// The package's remaining defaults are merged only when AUTH_SIGN_IN=embedded.
// Its users, sessions, keys and tables remain separate from Vora's.
return [
    'prefix' => env('AUTH_MANAGER_EMBEDDED_PREFIX', 'auth'),
    'config' => [
        'bherila-auth' => [
            // Provider administration uses its own screens and administrator guard.
            'audit' => ['table' => 'audit_log', 'routes_enabled' => false, 'admin_ability' => null],
            // MariaDB FK constraint names are schema-wide even though indexes
            // are table-scoped. These logical names differ from Vora's tables.
            'two_factor' => ['table' => 'two_factor_attempts'],
            // A finished password reset continues into vora, not the
            // provider's own home page, which has nothing for a member.
            'password_resets' => ['redirect_after_reset' => '/login'],
        ],
        // A member who signs in at the provider directly, or opens its home,
        // goes on to vora once vora is registered as the application `vora`
        // (docs/auth-modes.md). Administrators still see the provider home.
        'application-registry' => [
            'default_application' => env('AUTH_MANAGER_DEFAULT_APPLICATION', 'vora'),
        ],
        // Sign-in pages in vora's colours (routes/embedded-branding.php).
        // A deployment's own AUTH_BRANDING_* settings still win.
        'branding' => [
            'enabled' => (bool) env('AUTH_BRANDING_ENABLED', true),
            'stylesheet' => env('AUTH_BRANDING_STYLESHEET', '/'.trim((string) env('AUTH_MANAGER_EMBEDDED_PREFIX', 'auth'), '/').'/branding/theme-v1.css'),
        ],
    ],
];
