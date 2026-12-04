<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The account gates every signed-in session passes, whichever provider signed it
 * in. Registration and password sign-in belong to the identity provider
 * (ProviderSignInTest covers the OAuth flow).
 */
class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    // ─── Approval / verification gate ───────────────────────

    #[Test]
    public function test_pending_user_is_redirected_from_app_area(): void
    {
        $user = User::factory()->pendingApproval()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('approval.pending', ['source' => 'login']));
    }

    #[Test]
    public function test_unverified_user_is_redirected_to_verification(): void
    {
        $user = User::factory()->approved()->unverified()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('verification.notice'));
    }

    #[Test]
    public function test_approved_verified_user_can_access_app_area(): void
    {
        $user = User::factory()->approved()->create();

        $this->actingAs($user)->get('/me')->assertOk();
    }

    #[Test]
    public function test_disabled_user_is_logged_out_at_the_gate(): void
    {
        $user = User::factory()->approved()->disabled()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[Test]
    public function test_email_verification_link_marks_user_verified(): void
    {
        $user = User::factory()->approved()->unverified()->create();

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        // An already-approved user lands in the app, not on the pending page.
        $this->actingAs($user)->get($url)->assertRedirect($user->getLoginRedirectUrl());
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    #[Test]
    public function test_unapproved_user_verifying_email_lands_on_pending(): void
    {
        $user = User::factory()->pendingApproval()->unverified()->create();

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->actingAs($user)->get($url)->assertRedirect(route('approval.pending'));
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    #[Test]
    public function test_logout_ends_the_session(): void
    {
        $user = User::factory()->approved()->create();

        // With no provider end-session address configured, sign-out returns home.
        $this->actingAs($user)->post('/logout')->assertRedirect(route('home'));
        $this->assertGuest();
    }
}
