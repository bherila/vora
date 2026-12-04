<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Account\EmailChangeService;
use App\Support\RateLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Since local sign-in was removed, no session changes an account's email
 * here: the provider owns a bound account's address, and the only unbound
 * session is a designated emergency administrator's (EmergencyAccessTest).
 * What remains is that saves leave the address alone without checking a
 * password, and that a link mailed before the removal applies nothing.
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedUser(): User
    {
        return User::factory()->approved()->create([
            'email' => 'current@example.test',
            'email_verified_at' => now()->subDay(),
        ]);
    }

    #[Test]
    public function saving_other_fields_with_the_unchanged_email_needs_no_password(): void
    {
        $user = $this->verifiedUser();

        $this->actingAs($user)->patchJson('/api/account', ['name' => 'Renamed', 'email' => 'current@example.test'])
            ->assertOk();

        $this->assertSame('Renamed', $user->fresh()->name);
    }

    #[Test]
    public function saves_that_do_not_change_the_email_never_check_the_password(): void
    {
        Mail::fake();
        $user = $this->verifiedUser();

        // A wrong password would answer 422 if it were checked, so these prove it is not.
        foreach (range(1, RateLimits::PASSWORD_CHECKS_PER_MINUTE * 2) as $i) {
            $this->actingAs($user)->patchJson('/api/account', ['current_password' => 'guess'.$i])->assertOk();
            $this->actingAs($user)->patchJson('/api/account', ['email' => 'current@example.test', 'current_password' => 'guess'.$i])->assertOk();
            $this->actingAs($user)->patchJson('/api/account', ['display_name' => 'Edit '.$i, 'current_password' => 'guess'.$i])->assertOk();
        }
        $this->assertSame('Edit 12', $user->fresh()->display_name);
        Mail::assertNothingSent();
    }

    #[Test]
    public function a_refused_email_change_checks_no_password_and_sends_nothing(): void
    {
        Mail::fake();
        $user = $this->verifiedUser();

        foreach (['wrong', 'password'] as $password) {
            $this->actingAs($user)->patchJson('/api/account', ['email' => 'new@example.test', 'current_password' => $password])
                ->assertForbidden()->assertJsonPath('message', 'Your email is managed by your sign-in provider.');
        }

        $user->refresh();
        $this->assertSame('current@example.test', $user->email);
        $this->assertNull($user->pending_email);
        Mail::assertNothingSent();
    }

    #[Test]
    public function a_confirmation_link_mailed_before_local_sign_in_was_removed_applies_nothing(): void
    {
        $user = $this->verifiedUser();
        $user->forceFill(['pending_email' => 'new@example.test', 'pending_email_requested_at' => now()])->save();
        $url = app(EmailChangeService::class)->confirmationUrl($user, 'new@example.test');

        $this->actingAs($user)->get($url)
            ->assertRedirect(route('user.settings', ['email_change' => 'failed']));

        $user->refresh();
        $this->assertSame('current@example.test', $user->email);
        $this->assertNull($user->pending_email);
    }
}
