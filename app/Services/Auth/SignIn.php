<?php

namespace App\Services\Auth;

use BWH\Auth\OAuth\OAuthClient;
use RuntimeException;

/**
 * How people sign in to this installation. An auth-manager identity provider
 * always owns passwords, email codes and passkeys: either a separate one
 * ("provider", an external auth-manager) or one mounted inside this
 * application ("embedded"). Each installation chooses with AUTH_SIGN_IN; there
 * is no default, and an installation without a valid choice refuses to run.
 */
class SignIn
{
    public const PROVIDER = 'provider';

    public const EMBEDDED = 'embedded';

    public const MODES = [self::PROVIDER, self::EMBEDDED];

    /**
     * @throws RuntimeException when AUTH_SIGN_IN names no supported mode.
     */
    public static function mode(): string
    {
        $mode = config('auth.sign_in');

        if (! in_array($mode, self::MODES, true)) {
            throw new RuntimeException(sprintf(
                'Set AUTH_SIGN_IN to "provider" (a separate auth-manager) or "embedded" (auth-manager mounted under /auth), then rebuild the configuration cache. Got %s. Local sign-in was removed; see docs/auth-modes.md.',
                is_string($mode) && $mode !== '' ? '"'.$mode.'"' : 'nothing',
            ));
        }

        return (string) $mode;
    }

    /** The provider name every account binding is stored under. */
    public static function provider(): string
    {
        return (string) config('bherila-auth.oauth_client.provider');
    }

    /** Where people manage their password and passkeys: the provider's settings. */
    public static function accountSettingsUrl(): ?string
    {
        if (! OAuthClient::isConfigured()) {
            return null;
        }

        return rtrim((string) config('bherila-auth.oauth_client.base_url'), '/').'/settings';
    }
}
