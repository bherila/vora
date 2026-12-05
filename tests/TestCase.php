<?php

namespace Tests;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\User;
use App\Services\Auth\SignIn;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Base TestCase for all feature tests.
 *
 * Extends SafeTestCase, which restricts local tests to SQLite in-memory and
 * permits MariaDB only for its isolated CI service container.
 *
 * Usage:
 *   - Feature tests should extend this class
 *   - Use RefreshDatabase trait for tests that need a clean database
 *   - Use DatabaseTransactions trait for tests that should rollback changes
 *
 * Example:
 *   class MyFeatureTest extends TestCase
 *   {
 *       use RefreshDatabase;
 *
 *       public function test_something(): void
 *       {
 *           // Database is guaranteed to be an isolated test target
 *           $user = User::factory()->create();
 *           // ...
 *       }
 *   }
 */
abstract class TestCase extends SafeTestCase
{
    /**
     * Prepare each feature test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * Sign a test in the way the identity provider would. Every web session must
     * belong to an account bound to the configured provider and remember the
     * binding it signed in through (RequireProviderAccount), so an unbound
     * stored account is first bound to a synthetic subject, as its first
     * provider sign-in would bind it. Use actingAsUnbound() for a session the
     * middleware should refuse, or for a break-glass session.
     *
     * @param  string|null  $guard
     */
    public function be(Authenticatable $user, $guard = null): static
    {
        if ($user instanceof User && in_array($guard, [null, 'web'], true) && $user->exists) {
            if ($user->oauth_provider === null && $user->oauth_subject === null) {
                $user->forceFill(['oauth_provider' => SignIn::provider(), 'oauth_subject' => 'test-'.$user->getKey()])->saveQuietly();
            }
            $this->withSession([RequireProviderAccount::SESSION_KEY => [$user->oauth_provider, $user->oauth_subject]]);
            // A test that replays its session cookie has the next request load the
            // stored session, which would drop the binding just put in memory and
            // leave the previous account's: store it, as a provider callback would.
            if (isset($this->defaultCookies[config('session.cookie')])) {
                $this->app['session']->save();
            }
        }

        return parent::be($user, $guard);
    }

    /**
     * Sign a test in without binding the account or recording a provider
     * binding in the session.
     */
    protected function actingAsUnbound(Authenticatable $user, ?string $guard = null): static
    {
        return parent::be($user, $guard);
    }
}
