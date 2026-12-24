<?php

use App\Support\LogRetention;

// The package's remaining defaults are merged only when AUTH_SIGN_IN=embedded.
// Its users, sessions, keys and tables remain separate from Vora's.
return [
    'prefix' => env('AUTH_MANAGER_EMBEDDED_PREFIX', 'auth'),
    // Where a member who signs in at the provider's own pages goes: vora's sign-in.
    'home' => env('AUTH_MANAGER_EMBEDDED_HOME', '/login'),
    'config' => [
        'bherila-auth' => [
            // Provider administration uses its own screens and administrator guard.
            'audit' => [
                'table' => 'audit_log', 'routes_enabled' => false, 'admin_ability' => null,
                // The provider keeps its own sign-in log. It has the same limit as vora's
                // (config/bherila-auth.php): auth-manager:prune-audit-log deletes older rows
                // daily, except while any account is under a legal hold.
                'retention_days' => LogRetention::days(env('BHERILA_AUTH_AUDIT_RETENTION_DAYS', 365)),
                // Off whatever vora's own setting: that command would not wait for a legal hold.
                'anonymize_after_days' => null,
            ],
            // MariaDB FK constraint names are schema-wide even though indexes
            // are table-scoped. These logical names differ from Vora's tables.
            'two_factor' => ['table' => 'two_factor_attempts'],
            // A finished password reset continues into vora, not the
            // provider's own home page, which has nothing for a member.
            'password_resets' => ['redirect_after_reset' => '/login'],
        ],
        // A member who signs in at the provider directly, or opens its home,
        // goes straight on to vora's own sign-in, which the provider session
        // completes at once. Administrators still see the provider home. No
        // application needs registering for this.
        'branding' => [
            'enabled' => (bool) env('AUTH_BRANDING_ENABLED', true),
            // Sign-in pages in vora's colours, as configuration rather than a
            // stylesheet route. A deployment's own AUTH_BRANDING_STYLESHEET
            // still loads after them and wins.
            'colors' => [
                'light' => [
                    'background' => '0 0% 99%',
                    'foreground' => '0 0% 10%',
                    'primary' => '240 5.9% 10%',
                    'primary-foreground' => '0 0% 98%',
                    'accent' => '240 4.8% 95.9%',
                    'accent-foreground' => '240 5.9% 10%',
                    'card' => '0 0% 100%',
                    'card-foreground' => '240 10% 3.9%',
                    'border' => '0 0% 85%',
                    'input' => '0 0% 80%',
                    'ring' => '240 5% 64.9%',
                ],
                'dark' => [
                    'background' => '0 0% 6%',
                    'foreground' => '0 0% 96%',
                    'primary' => '0 0% 98%',
                    'primary-foreground' => '240 5.9% 10%',
                    'accent' => '240 3.7% 15.9%',
                    'accent-foreground' => '0 0% 98%',
                    'card' => '240 10% 3.9%',
                    'card-foreground' => '0 0% 98%',
                    'border' => '0 0% 20%',
                    'input' => '0 0% 25%',
                    'ring' => '240 4.9% 83.9%',
                ],
            ],
        ],
    ],
];
