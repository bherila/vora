<?php

namespace Tests\Feature\Auth;

use App\Models\MailDelivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerificationDeliveryStatusTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(?User $user, string $recipient, string $status, string $type = 'VerifyEmail', int $minutesAgo = 1): MailDelivery
    {
        return MailDelivery::create([
            'mailer' => 'hybrid', 'provider_message_id' => uniqid('msg-'), 'recipient' => $recipient, 'user_id' => $user?->id,
            'type' => $type, 'status' => $status, 'sent_at' => now()->subMinutes($minutesAgo), 'status_at' => now(),
        ]);
    }

    public function test_verification_never_reports_mailbox_delivery_outcomes(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'guest@exmaple.test']);
        $this->actingAs($user)->getJson('/email/verification-status')->assertOk()
            ->assertJsonPath('data.email', 'guest@exmaple.test')->assertJsonPath('data.verified', false)->assertJsonPath('data.delivery', null);

        foreach (['sent', 'bounced', 'blocked', 'failed', 'deferred', 'delivered'] as $outcome) {
            $this->delivery($user, $user->email, $outcome);
            $this->getJson('/email/verification-status')->assertOk()->assertExactJson([
                'success' => true,
                'data' => ['email' => $user->email, 'verified' => false, 'delivery' => null],
            ]);
        }

        $user->update(['email' => 'guest@example.test']);
        $this->getJson('/email/verification-status')->assertOk()->assertJsonPath('data.email', 'guest@example.test')->assertJsonPath('data.delivery', null);
    }

    public function test_requires_sign_in(): void
    {
        $this->getJson('/email/verification-status')->assertUnauthorized();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->getJson('/email/verification-status')->assertOk()->assertJsonMissingPath('data.email_locked');
    }
}
