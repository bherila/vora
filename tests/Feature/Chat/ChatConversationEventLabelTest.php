<?php

namespace Tests\Feature\Chat;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\User;
use App\Services\Chat\ChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Sending an Event photo privately: the conversation list can say, for one
 * of the sender's own Event uploads, whether each person can see that Event.
 */
class ChatConversationEventLabelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
    }

    public function test_each_conversation_says_whether_the_other_person_can_see_the_photos_event(): void
    {
        User::factory()->admin()->create(); // Account 1 always retains organizer access.
        [$alice, $guest, $outsider] = User::factory()->approved()->count(3)->create()->all();
        $this->mutual($alice, $guest);
        $this->mutual($alice, $outsider);
        $chat = app(ChatService::class);
        $withGuest = $chat->conversationBetween($alice, $guest);
        $withOutsider = $chat->conversationBetween($alice, $outsider);
        $event = Event::create(['name' => 'Shower', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $event->members()->attach([$alice->id, $guest->id]);
        $photo = $this->eventPhoto($alice, $event);

        $chat->send($alice, $withOutsider, (string) Str::ulid(), 'Private photo', $photo->ulid);

        $rows = collect($this->actingAs($alice)->getJson('/api/chat/conversations?media='.$photo->ulid)->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$withGuest->ulid]['in_event']);
        $this->assertFalse($rows[$withGuest->ulid]['media_sent']);
        $this->assertFalse($rows[$withOutsider->ulid]['in_event']);
        // Marked however long ago it was sent, not only within the first page of sends.
        $this->assertTrue($rows[$withOutsider->ulid]['media_sent']);

        // Keeping an upload does not preserve access to the attendee directory.
        $event->members()->detach($alice->id);
        $afterLeaving = $this->getJson('/api/chat/conversations?media='.$photo->ulid)->assertOk()->json('data');
        $this->assertCount(2, $afterLeaving);
        foreach ($afterLeaving as $row) {
            $this->assertArrayNotHasKey('in_event', $row);
        }

        // Without the parameter the list is unchanged.
        $plain = $this->getJson('/api/chat/conversations')->assertOk()->json('data');
        $this->assertArrayNotHasKey('in_event', $plain[0]);
    }

    public function test_an_event_open_to_everyone_includes_every_approved_account(): void
    {
        [$alice, $friend] = User::factory()->approved()->count(2)->create()->all();
        $this->mutual($alice, $friend);
        app(ChatService::class)->conversationBetween($alice, $friend);
        $event = Event::create(['name' => 'Party', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $photo = $this->eventPhoto($alice, $event);

        $this->actingAs($alice)->getJson('/api/chat/conversations?media='.$photo->ulid)
            ->assertOk()->assertJsonPath('data.0.in_event', true);
    }

    public function test_someone_elses_photo_or_a_non_event_photo_adds_nothing(): void
    {
        [$alice, $ben] = User::factory()->approved()->count(2)->create()->all();
        $this->mutual($alice, $ben);
        app(ChatService::class)->conversationBetween($alice, $ben);
        $event = Event::create(['name' => 'Shower', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $event->members()->attach([$alice->id, $ben->id]);
        $bensPhoto = $this->eventPhoto($ben, $event);
        $galleryPhoto = Media::factory()->for($alice)->approved()->create(['purpose' => MediaPurpose::Gallery]);

        foreach ([$bensPhoto->ulid, $galleryPhoto->ulid, '01JZZZZZZZZZZZZZZZZZZZZZZZ'] as $ulid) {
            $row = $this->actingAs($alice)->getJson('/api/chat/conversations?media='.$ulid)->assertOk()->json('data.0');
            $this->assertArrayNotHasKey('in_event', $row);
        }
        $this->getJson('/api/chat/conversations?media=not-a-ulid')->assertUnprocessable();
    }

    private function eventPhoto(User $owner, Event $event): Media
    {
        return Media::factory()->for($owner)->approved()->preparedForReview()->create(['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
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
