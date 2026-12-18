<?php

namespace Tests\Feature\Chat;

use App\Models\Event;
use App\Models\User;
use App\Services\Privacy\BlockService;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class EventChatTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_invitee_can_accept_and_sending_requires_current_shared_membership(): void
    {
        [$sender,$guest,$event] = $this->pair();
        $ask = "/api/chat/requests/{$guest->public_ulid}/ask";
        $accept = "/api/chat/requests/{$sender->public_ulid}/accept";
        $this->actingAs($sender)->postJson($ask, ['body' => 'hi'])->assertUnprocessable();
        $this->postJson($ask)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson($ask)->assertOk();
        $this->postJson('/api/chat/conversations', ['recipient_id' => $guest->public_ulid])->assertUnprocessable();
        $this->postJson("/api/chat/requests/{$guest->public_ulid}/accept")->assertNotFound();
        $this->assertDatabaseCount('chat_conversations', 0);
        $this->actingAs($guest)->getJson('/api/chat/conversations')->assertJsonPath('requests.0.id', $sender->public_ulid);
        $this->getJson('/api/chat/unread-count')->assertJsonPath('data.count', 1);
        $id = $this->postJson($accept)->assertOk()->json('data.conversation');
        $this->getJson('/api/chat/unread-count')->assertJsonPath('data.count', 0);
        $send = "/api/chat/conversations/$id/messages";
        $this->actingAs($sender)->postJson($send, ['body' => 'hi', 'client_message_id' => (string) Str::ulid()])->assertSuccessful();
        $event->members()->detach($sender);
        $this->postJson($send, ['body' => 'bye', 'client_message_id' => (string) Str::ulid()])->assertUnprocessable();
    }

    public function test_admin_role_is_not_membership_and_block_removes_incoming_request(): void
    {
        [$a,$b] = $this->pair();
        $ask = "/api/chat/requests/{$b->public_ulid}/ask";
        $this->actingAs(User::factory()->admin()->create())->postJson($ask)->assertNotFound();
        $this->actingAs($a)->postJson($ask)->assertOk();
        app(BlockService::class)->block($b, $a);
        $this->actingAs($b)->getJson('/api/chat/conversations')->assertJsonCount(0, 'requests');
        $this->postJson("/api/chat/requests/{$a->public_ulid}/accept")->assertNotFound();
    }

    public function test_declines_do_not_allow_repeated_requests(): void
    {
        [$a,$b] = $this->pair();
        $ask = "/api/chat/requests/{$b->public_ulid}/ask";
        $this->actingAs($a)->postJson($ask)->assertOk();
        $this->actingAs($b)->postJson("/api/chat/requests/{$a->public_ulid}/decline")->assertOk();
        $this->actingAs($a)->postJson($ask)->assertJsonPath('data.status', 'pending');
        $this->actingAs($b)->getJson('/api/chat/conversations')->assertJsonCount(0, 'requests');
    }

    /** @return array{User,User,Event} */
    private function pair(): array
    {
        app(SiteFeatures::class)->save(['events' => true, 'following' => false, 'chat' => true], [], 0);
        [$a,$b] = User::factory()->approved()->count(2)->create();
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'specific']);
        $event->members()->attach([$a->id, $b->id]);

        return [$a, $b, $event];
    }
}
