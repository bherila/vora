<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuthRateLimitTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function verification_status_polling_does_not_use_up_the_link_click(): void
    {
        $user = User::factory()->approved()->unverified()->create();

        // Three minutes of the verify-email page's 10-second polling.
        foreach (range(1, 18) as $ignored) {
            $this->actingAs($user)->getJson('/email/verification-status')->assertOk();
        }

        $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
        $this->actingAs($user)->get($url)->assertRedirect();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }
}
