<?php

namespace Tests\Feature\Chat;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\User;
use App\Services\Chat\ChatService;
use App\Services\Privacy\BlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatMediaSendsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sender_lists_only_their_own_sends_of_the_media_newest_first(): void
    {
        [$alice, $ben, $cara] = $this->users(3);
        $this->mutual($alice, $ben);
        $this->mutual($alice, $cara);
        $service = app(ChatService::class);
        $withBen = $service->conversationBetween($alice, $ben);
        $withCara = $service->conversationBetween($alice, $cara);
        $photo = $this->photo($alice);
        $other = $this->photo($alice);

        $first = $service->send($alice, $withBen, (string) Str::ulid(), 'Private photo', $photo->ulid);
        $this->travel(1)->minutes();
        $service->send($alice, $withBen, (string) Str::ulid(), 'text only');
        $service->send($alice, $withCara, (string) Str::ulid(), 'Private photo', $other->ulid);
        $this->travel(1)->minutes();
        $second = $service->send($alice, $withCara, (string) Str::ulid(), 'Private photo', $photo->ulid);

        $response = $this->actingAs($alice)->getJson("/api/chat/media/{$photo->ulid}/sends")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->ulid)
            ->assertJsonPath('data.0.conversation_id', $withCara->ulid)
            ->assertJsonPath('data.0.other_user.id', $cara->public_ulid)
            ->assertJsonPath('data.0.other_user.display_name', $cara->display_name)
            ->assertJsonPath('data.0.can_unsend', true)
            ->assertJsonPath('data.0.sent_at', $second->created_at?->toIso8601String())
            ->assertJsonPath('data.1.id', $first->ulid)
            ->assertJsonPath('data.1.conversation_id', $withBen->ulid)
            ->assertJsonPath('data.1.other_user.id', $ben->public_ulid);

        $this->assertSame(
            ['id', 'conversation_id', 'other_user', 'can_unsend', 'saved', 'expires_at', 'sent_at'],
            array_keys($response->json('data.0')),
        );
        $this->assertSame(
            ['id', 'display_name', 'avatar_url', 'avatar_crop'],
            array_keys($response->json('data.0.other_user')),
        );
        $response->assertJsonMissing(['id' => $ben->id])->assertDontSee('"body"', false);

        // The listed ids are the ones the existing unsend route takes.
        $this->deleteJson("/api/chat/conversations/{$withCara->ulid}/messages/{$second->ulid}")->assertOk();
        $this->getJson("/api/chat/media/{$photo->ulid}/sends")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $first->ulid);
    }

    public function test_recipient_outsider_and_unknown_ids_all_answer_the_same_empty_list(): void
    {
        [$alice, $ben, $outsider] = $this->users(3);
        $this->mutual($alice, $ben);
        $service = app(ChatService::class);
        $conversation = $service->conversationBetween($alice, $ben);
        $photo = $this->photo($alice);
        $message = $service->send($alice, $conversation, (string) Str::ulid(), 'Private photo', $photo->ulid);
        $service->markRead($ben, $conversation, $message);
        $bensPhoto = $this->photo($ben);
        $unsentPhoto = $this->photo($alice);

        $empty = ['success' => true, 'data' => [], 'next_cursor' => null];
        $responses = [
            $this->actingAs($ben)->getJson("/api/chat/media/{$photo->ulid}/sends"),
            $this->actingAs($outsider)->getJson("/api/chat/media/{$photo->ulid}/sends"),
            $this->actingAs($alice)->getJson('/api/chat/media/'.Str::ulid().'/sends'),
            $this->actingAs($alice)->getJson("/api/chat/media/{$bensPhoto->ulid}/sends"),
            $this->actingAs($alice)->getJson("/api/chat/media/{$unsentPhoto->ulid}/sends"),
        ];

        foreach ($responses as $response) {
            $response->assertOk()->assertExactJson($empty);
        }

        $this->actingAs($alice)->getJson('/api/chat/media/not-a-ulid/sends')->assertNotFound();
    }

    public function test_unsent_and_expired_sends_are_left_out_and_viewed_ones_cannot_be_unsent(): void
    {
        // The expiry is compared to the second.
        $this->freezeSecond();
        [$alice, $ben, $cara] = $this->users(3);
        $this->mutual($alice, $ben);
        $this->mutual($alice, $cara);
        $service = app(ChatService::class);
        $withBen = $service->conversationBetween($alice, $ben);
        $withCara = $service->conversationBetween($alice, $cara);
        $photo = $this->photo($alice);

        $unsent = $service->send($alice, $withBen, (string) Str::ulid(), 'Private photo', $photo->ulid);
        $service->unsend($alice, $withBen, $unsent);
        $viewed = $service->send($alice, $withCara, (string) Str::ulid(), 'Private photo', $photo->ulid);
        $service->markRead($cara, $withCara, $viewed);

        $url = "/api/chat/media/{$photo->ulid}/sends";
        $viewedAt = now();
        $this->actingAs($alice)->getJson($url)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $viewed->ulid)
            ->assertJsonPath('data.0.can_unsend', false)
            ->assertJsonPath('data.0.saved', false)
            ->assertJsonPath('data.0.expires_at', $viewedAt->copy()->addHours(12)->toIso8601String());

        // Saved in chat by the recipient: it no longer expires.
        $this->actingAs($cara)->putJson("/api/chat/conversations/{$withCara->ulid}/messages/{$viewed->ulid}/saved")->assertOk();
        $this->actingAs($alice)->getJson($url)
            ->assertJsonPath('data.0.saved', true)
            ->assertJsonPath('data.0.expires_at', null);
        $this->actingAs($cara)->deleteJson("/api/chat/conversations/{$withCara->ulid}/messages/{$viewed->ulid}/saved")->assertOk();

        $this->travel(12)->hours();
        $this->actingAs($alice)->getJson($url)->assertExactJson(['success' => true, 'data' => [], 'next_cursor' => null]);
    }

    public function test_threads_hidden_or_denied_by_a_block_are_left_out(): void
    {
        [$alice, $ben, $cara] = $this->users(3);
        $this->mutual($alice, $ben);
        $this->mutual($alice, $cara);
        $service = app(ChatService::class);
        $withBen = $service->conversationBetween($alice, $ben);
        $withCara = $service->conversationBetween($alice, $cara);
        $photo = $this->photo($alice);
        $service->send($alice, $withBen, (string) Str::ulid(), 'Private photo', $photo->ulid);
        $service->send($alice, $withCara, (string) Str::ulid(), 'Private photo', $photo->ulid);
        $url = "/api/chat/media/{$photo->ulid}/sends";

        $this->actingAs($alice)->getJson($url)->assertJsonCount(2, 'data');

        // Alice blocks Ben: the thread is hidden from her.
        app(BlockService::class)->block($alice, $ben);
        // Cara blocks Alice: Alice is denied the thread.
        app(BlockService::class)->block($cara, $alice);

        $this->actingAs($alice)->getJson($url)->assertExactJson(['success' => true, 'data' => [], 'next_cursor' => null]);
        $this->assertSame(2, ChatMessage::query()->count());
    }

    public function test_the_list_pages_fifty_sends_at_a_time(): void
    {
        [$alice, $ben] = $this->users(2);
        $this->mutual($alice, $ben);
        $service = app(ChatService::class);
        $conversation = $service->conversationBetween($alice, $ben);
        $photo = $this->photo($alice);
        $sent = [];
        for ($i = 0; $i < 51; $i++) {
            $sent[] = $service->send($alice, $conversation, (string) Str::ulid(), 'Private photo', $photo->ulid)->ulid;
            $this->travel(1)->seconds();
        }

        $first = $this->actingAs($alice)->getJson("/api/chat/media/{$photo->ulid}/sends")
            ->assertOk()
            ->assertJsonCount(50, 'data');
        $this->assertSame(array_reverse(array_slice($sent, 1)), $first->json('data.*.id'));
        $cursor = $first->json('next_cursor');
        $this->assertIsString($cursor);

        // The oldest send is on the next page, which is the last.
        $this->getJson("/api/chat/media/{$photo->ulid}/sends?cursor=".urlencode($cursor))
            ->assertOk()
            ->assertJsonPath('data.0.id', $sent[0])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('next_cursor', null);
        $this->getJson("/api/chat/media/{$photo->ulid}/sends?cursor=not-a-cursor")->assertUnprocessable();
        $this->assertSame(1, ChatConversation::query()->count());
    }

    /** @return list<User> */
    private function users(int $count): array
    {
        return User::factory()->approved()->count($count)->create()->all();
    }

    private function photo(User $owner): Media
    {
        return Media::factory()->for($owner)->approved()->preparedForReview()->create();
    }

    private function mutual(User $first, User $second): void
    {
        foreach ([[$first, $second], [$second, $first]] as [$requester, $recipient]) {
            FollowRequest::query()->create([
                'requester_id' => $requester->id,
                'recipient_id' => $recipient->id,
                'status' => FollowRequest::STATUS_ACCEPTED,
                'responded_at' => now(),
            ]);
        }
    }
}
