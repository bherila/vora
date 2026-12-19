<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Models\Block;
use App\Models\Event;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Notifications\PostCommentedOn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventDiscussionTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private User $owner;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.feed' => false, 'instance.modules.explore' => false, 'instance.modules.galleries' => false, 'instance.modules.following' => false]);
        Notification::fake();
        User::factory()->admin()->create(['id' => 100]);
        $this->viewer = User::factory()->approved()->create();
        $this->owner = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $this->event->members()->attach([$this->viewer->id, $this->owner->id]);
        $this->actingAs($this->viewer);
    }

    private function photo(): Media
    {
        return Media::factory()->for($this->owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id,
            'discoverable' => false, 'announce_on_approval' => false,
        ]);
    }

    public function test_moving_a_photo_cannot_take_its_discussion_to_another_audience(): void
    {
        $photo = $this->photo();
        $this->postJson("/api/events/media/{$photo->ulid}/comments", ['body' => 'For these guests only'])->assertCreated();
        $target = Event::create(['name' => 'Other guests', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->actingAs($this->owner)->postJson('/api/events/media/organize', [
            'action' => 'move', 'event' => $this->event->ulid, 'destination' => $target->ulid, 'files' => [$photo->ulid],
        ])->assertUnprocessable();
        $this->assertSame($this->event->id, $photo->fresh()->event_id);
    }

    public function test_visible_versions_share_roots_and_replies_follow_the_parent_after_a_split(): void
    {
        $a = $this->photo();
        $b = $this->photo();
        $first = "/api/events/media/{$a->ulid}/comments";
        $second = "/api/events/media/{$b->ulid}/comments";
        $this->getJson($first)->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('posts', 0);
        $id = $this->postJson($first, ['body' => 'One'])->assertCreated()->json('data.id');
        $this->postJson($second, ['body' => 'Two'])->assertCreated();
        $this->postJson($second, ['body' => 'Reply', 'parent_id' => $id])->assertUnprocessable();
        $tag = $this->getJson($second)->assertJsonCount(1, 'data')->headers->get('ETag');
        Media::query()->whereKey([$a->id, $b->id])->update(['version_group_ulid' => (string) Str::ulid()]);
        $this->getJson($second, ['If-None-Match' => $tag])->assertOk()->assertJsonCount(2, 'data');
        $this->postJson($second, ['body' => 'Reply', 'parent_id' => $id])->assertCreated();
        $this->getJson('/api/events/media')->assertOk()->assertJsonPath('data.0.discussion_count', 3);
        $this->getJson($first)->assertJsonCount(3, 'data');
        Media::query()->whereKey($b->id)->update(['version_group_ulid' => null]);
        $this->getJson($first)->assertJsonCount(2, 'data')->assertJsonPath('data.1.body', 'Reply');
        $this->getJson($second)->assertJsonCount(1, 'data')->assertJsonPath('data.0.body', 'Two');
        $this->deleteJson("$second/$id")->assertNotFound();
        $this->deleteJson("$first/$id")->assertOk();
    }

    public function test_identical_group_keys_cannot_expose_another_event_or_a_hidden_version(): void
    {
        $other = Event::create(['name' => 'Dinner', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $differentOwner = User::factory()->approved()->create();
        $this->event->members()->attach($differentOwner);
        $a = $this->photo();
        $b = $this->photo();
        $c = $this->photo();
        $b->forceFill(['user_id' => $differentOwner->id])->save();
        $c->forceFill(['event_id' => $other->id])->save();
        Media::query()->whereKey([$a->id, $b->id, $c->id])->update(['version_group_ulid' => (string) Str::ulid()]);
        $url = "/api/events/media/{$a->ulid}";
        $this->postJson("/api/events/media/{$b->ulid}/comments", ['body' => 'Other version'])->assertCreated();
        $this->postJson("/api/events/media/{$c->ulid}/comments", ['body' => 'Other event'])->assertCreated();
        $this->getJson("$url/comments")->assertJsonCount(1, 'data')->assertJsonPath('data.0.body', 'Other version');
        $this->getJson($url)->assertJsonPath('data.discussion_count', 1);
        Block::create(['blocker_id' => $differentOwner->id, 'blocked_user_id' => $this->viewer->id]);
        $this->getJson("$url/comments")->assertJsonCount(0, 'data');
        $this->getJson($url)->assertJsonPath('data.discussion_count', 0);
    }

    public function test_event_video_comments_are_private_to_the_event_and_link_to_the_viewer(): void
    {
        $media = Media::factory()->video()->for($this->owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id,
            'discoverable' => false, 'announce_on_approval' => false,
        ]);
        $url = "/api/events/media/{$media->ulid}/comments";
        $id = $this->postJson($url, ['body' => 'Great clip'])->assertCreated()->json('data.id');
        Notification::assertSentTo($this->owner, PostCommentedOn::class,
            fn ($notification) => $notification->toArray($this->owner)['url'] === '/events?item='.$media->ulid);
        $this->getJson($url)->assertJsonPath('data.0.body', 'Great clip');
        $this->actingAs(User::factory()->approved()->create())->getJson($url)->assertNotFound();
        $this->actingAs(User::findOrFail(100))->deleteJson("$url/$id")->assertOk();
        $this->actingAs($this->viewer)->getJson($url)->assertJsonMissing(['body' => 'Great clip']);
    }

    public function test_membership_and_switches_guard_every_route_including_generic_post_access(): void
    {
        $media = $this->photo();
        $url = "/api/events/media/{$media->ulid}/comments";
        $id = $this->postJson($url, ['body' => 'Hello'])->assertCreated()->json('data.id');
        $post = Post::sole();
        $this->assertTrue($post->is_feed_hidden);
        config(['instance.modules.feed' => true, 'instance.modules.explore' => true]);
        $this->actingAs($this->owner)->getJson("/api/posts/{$post->id}/comments")->assertForbidden();
        $this->postJson("/api/posts/{$post->id}/comments", ['body' => 'No'])->assertNotFound();
        $this->deleteJson("/api/posts/{$post->id}/comments/$id")->assertNotFound();
        $this->event->update(['discussions_enabled' => false]);
        $this->getJson($url)->assertNotFound();
        $this->event->update(['discussions_enabled' => true]);
        config(['instance.modules.discussions' => false]);
        $this->getJson($url)->assertNotFound();
        config(['instance.modules.discussions' => true]);
        $this->event->members()->detach($this->owner);
        $this->getJson($url)->assertNotFound();
        $this->postJson($url, ['body' => 'No'])->assertNotFound();
        $this->deleteJson("$url/$id")->assertNotFound();
    }
}
