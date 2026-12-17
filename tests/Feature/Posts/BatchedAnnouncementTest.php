<?php

namespace Tests\Feature\Posts;

use App\Enums\Audience;
use App\Enums\ModerationStatus;
use App\Jobs\NotifyFollowersOfPost;
use App\Models\Character;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Post\AnnouncementPostService;
use App\Services\Post\CanonicalDiscussionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Gallery uploads sent together, or by one identity within a few minutes,
 * share one feed update while their privacy is identical.
 */
class BatchedAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->owner = User::factory()->approved()->create();
        Queue::fake();
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(array $attributes = []): Media
    {
        return Media::factory()->for($this->owner)->create(['announce_on_approval' => true] + $attributes);
    }

    /** @return list<int> */
    private function shown(Post $post): array
    {
        return $post->attachments()->orderBy('position')->pluck('attachable_id')->map('intval')->all();
    }

    public function test_items_uploaded_together_share_one_update_and_notify_once(): void
    {
        $batch = (string) Str::uuid();
        $items = collect(range(1, 6))->map(fn () => $this->item(['upload_batch' => $batch]));

        $items->each(fn (Media $item) => $item->approve($this->admin));

        $post = Post::query()->sole();
        $this->assertTrue($post->is_announcement);
        $this->assertSame($items->pluck('id')->all(), $this->shown($post));
        $this->assertSame([$post->id], $items->map(fn (Media $item) => $item->fresh()->announcement_post_id)->unique()->values()->all());
        Queue::assertPushed(NotifyFollowersOfPost::class, 1);
    }

    public function test_a_batch_groups_items_far_apart_in_time(): void
    {
        $batch = (string) Str::uuid();
        $first = $this->item(['upload_batch' => $batch, 'created_at' => now()->subHours(2)]);
        $second = $this->item(['upload_batch' => $batch]);

        $first->approve($this->admin);
        $second->approve($this->admin);

        $this->assertSame([$first->id, $second->id], $this->shown(Post::query()->sole()));
    }

    public function test_items_without_a_batch_group_within_the_time_window_only(): void
    {
        $first = $this->item(['created_at' => now()->subMinutes(40)]);
        $near = $this->item(['created_at' => now()->subMinutes(30)]);
        $far = $this->item();

        $first->approve($this->admin);
        $near->approve($this->admin);
        $far->approve($this->admin);

        $posts = Post::query()->orderBy('id')->get();
        $this->assertCount(2, $posts);
        $this->assertSame([$first->id, $near->id], $this->shown($posts[0]));
        $this->assertSame([$far->id], $this->shown($posts[1]));
    }

    public function test_items_approved_hours_later_still_join_their_batch(): void
    {
        $batch = (string) Str::uuid();
        $first = $this->item(['upload_batch' => $batch]);
        $second = $this->item(['upload_batch' => $batch]);

        $first->approve($this->admin);
        $this->travel(6)->hours();
        $second->approve($this->admin);

        $this->assertSame([$first->id, $second->id], $this->shown(Post::query()->sole()));
    }

    public function test_different_identity_or_privacy_never_shares_an_update(): void
    {
        $batch = (string) Str::uuid();
        $persona = Character::factory()->for($this->owner)->create();
        $everyone = $this->item(['upload_batch' => $batch]);
        $followers = $this->item(['upload_batch' => $batch, 'audience' => Audience::Followers]);
        $unlisted = $this->item(['upload_batch' => $batch, 'discoverable' => false]);
        $asPersona = $this->item(['upload_batch' => $batch, 'character_id' => $persona->id]);
        $other = Media::factory()->for(User::factory()->approved()->create())->create(['announce_on_approval' => true, 'upload_batch' => $batch]);

        foreach ([$everyone, $followers, $unlisted, $asPersona, $other] as $item) {
            $item->approve($this->admin);
        }

        $this->assertSame(5, Post::query()->count());
    }

    public function test_specific_people_items_share_an_update_only_with_the_same_people(): void
    {
        $batch = (string) Str::uuid();
        [$ann, $bo] = User::factory()->approved()->count(2)->create()->all();
        $first = $this->item(['upload_batch' => $batch, 'audience' => Audience::SpecificPeople]);
        $first->syncAudienceMembers([$ann->id]);
        $same = $this->item(['upload_batch' => $batch, 'audience' => Audience::SpecificPeople]);
        $same->syncAudienceMembers([$ann->id]);
        $different = $this->item(['upload_batch' => $batch, 'audience' => Audience::SpecificPeople]);
        $different->syncAudienceMembers([$bo->id]);

        foreach ([$first, $same, $different] as $item) {
            $item->approve($this->admin);
        }

        $this->assertSame([$first->id, $same->id], $this->shown(Post::query()->orderBy('id')->firstOrFail()));
        $this->assertSame(2, Post::query()->count());
    }

    public function test_a_rejected_item_leaves_the_update_and_returns_when_approved_again(): void
    {
        $batch = (string) Str::uuid();
        [$first, $second, $third] = collect(range(1, 3))->map(fn () => $this->item(['upload_batch' => $batch]))->all();
        foreach ([$first, $second, $third] as $item) {
            $item->approve($this->admin);
        }
        $post = Post::query()->sole();

        $second->fresh()->reject($this->admin);
        $this->assertSame([$first->id, $third->id], $this->shown($post));
        $this->assertSame(ModerationStatus::Approved, $post->fresh()->moderation_status);

        $second->fresh()->approve($this->admin);
        $this->assertEqualsCanonicalizing([$first->id, $second->id, $third->id], $this->shown($post));
        $this->assertSame(1, Post::query()->count());
    }

    public function test_the_update_hides_when_nothing_in_it_is_shown_and_returns_with_an_item(): void
    {
        $batch = (string) Str::uuid();
        $first = $this->item(['upload_batch' => $batch]);
        $second = $this->item(['upload_batch' => $batch]);
        $first->approve($this->admin);
        $second->approve($this->admin);
        $post = Post::query()->sole();

        $first->fresh()->reject($this->admin);
        $second->fresh()->reject($this->admin);
        $this->assertSame(ModerationStatus::Pending, $post->fresh()->moderation_status);

        $first->fresh()->approve($this->admin);
        $this->assertSame(ModerationStatus::Approved, $post->fresh()->moderation_status);
        $this->assertSame([$first->id], $this->shown($post));

        $second->fresh()->approve($this->admin);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $this->shown($post));
        Queue::assertPushed(NotifyFollowersOfPost::class, 1);
    }

    public function test_an_item_whose_privacy_changes_moves_to_its_own_update_without_notifying_again(): void
    {
        $batch = (string) Str::uuid();
        [$first, $second, $third] = collect(range(1, 3))->map(fn () => $this->item(['upload_batch' => $batch]))->all();
        foreach ([$first, $second, $third] as $item) {
            $item->approve($this->admin);
        }
        $post = Post::query()->sole();

        $second->fresh()->forceFill(['audience' => Audience::Followers])->save();

        $this->assertSame([$first->id, $third->id], $this->shown($post));
        $this->assertSame(Audience::Everyone, $post->fresh()->audience);
        $moved = Post::query()->whereKeyNot($post->id)->sole();
        $this->assertSame(Audience::Followers, $moved->audience);
        $this->assertSame([$second->id], $this->shown($moved));
        Queue::assertPushed(NotifyFollowersOfPost::class, 1);
    }

    public function test_each_item_in_a_shared_update_keeps_its_own_discussion(): void
    {
        $batch = (string) Str::uuid();
        $first = $this->item(['upload_batch' => $batch]);
        $second = $this->item(['upload_batch' => $batch]);
        $first->approve($this->admin);
        $this->assertSame(Post::query()->sole()->id, $first->fresh()->canonical_post_id);

        $second->approve($this->admin);
        $update = Post::query()->sole();
        $this->assertNull($first->fresh()->canonical_post_id);

        $discussions = app(CanonicalDiscussionService::class);
        $firstThread = $discussions->resolveFor($first->fresh());
        $secondThread = $discussions->resolveFor($second->fresh());
        $this->assertFalse($firstThread->is($update));
        $this->assertFalse($firstThread->is($secondThread));
        $this->assertTrue($firstThread->is_feed_hidden);
        $this->assertSame($update->id, $first->fresh()->announcement_post_id);
    }

    public function test_an_update_discussed_as_one_item_is_not_shared_and_its_comments_follow_that_item(): void
    {
        $batch = (string) Str::uuid();
        $first = $this->item(['upload_batch' => $batch]);
        $second = $this->item(['upload_batch' => $batch]);
        $first->approve($this->admin);
        $update = Post::query()->sole();
        $comment = $update->comments()->make(['user_id' => $this->owner->id, 'body' => 'Lovely']);
        $comment->moderation_status = ModerationStatus::Approved;
        $comment->save();

        $second->approve($this->admin);

        // The second item starts its own update rather than joining a
        // discussion about the first.
        $this->assertSame([$first->id], $this->shown($update));
        $this->assertSame($update->id, $first->fresh()->canonical_post_id);
        $this->assertNotSame($update->id, $second->fresh()->announcement_post_id);
        $this->assertSame(1, PostComment::query()->count());

        // Narrowing the first item narrows its discussion, comments included.
        $first->fresh()->forceFill(['audience' => Audience::Followers])->save();
        $this->assertSame(Audience::Followers, $update->fresh()->audience);
        $stranger = User::factory()->approved()->create();
        $this->actingAs($stranger)->getJson("/api/posts/{$update->id}/comments")->assertForbidden();
        $this->actingAs($stranger)->getJson("/api/posts/{$second->fresh()->announcement_post_id}/comments")->assertOk();
    }

    public function test_deleting_the_update_never_announces_its_items_again(): void
    {
        $batch = (string) Str::uuid();
        $first = $this->item(['upload_batch' => $batch]);
        $second = $this->item(['upload_batch' => $batch]);
        $first->approve($this->admin);
        $second->approve($this->admin);

        Post::query()->sole()->delete();
        $first->fresh()->forceFill(['title' => 'Renamed'])->save();
        $second->fresh()->reject($this->admin);
        $second->fresh()->approve($this->admin);

        $this->assertSame(0, Post::query()->count());

        // A new item from the same batch is announced on its own.
        $later = $this->item(['upload_batch' => $batch]);
        $later->approve($this->admin);
        $this->assertSame([$later->id], $this->shown(Post::query()->sole()));
    }

    /**
     * One upload batch announces once however many items it holds (it is
     * submitted in chunks of at most 100); listings carry the first page of
     * attachments and the total, and the rest are read a bounded page at a
     * time. Grouping by upload time alone still stops at MAX_BATCH_ITEMS.
     */
    public function test_an_update_holds_its_whole_batch_and_serves_attachments_a_page_at_a_time(): void
    {
        $this->partialMock(FileStorageService::class, fn ($mock) => $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view'));
        $batch = (string) Str::uuid();
        $items = collect(range(1, AnnouncementPostService::MAX_BATCH_ITEMS + 1))->map(fn () => $this->item(['upload_batch' => $batch]));

        $items->each(fn (Media $item) => $item->approve($this->admin));

        $post = Post::query()->withCount('attachments')->sole();
        $this->assertSame(AnnouncementPostService::MAX_BATCH_ITEMS + 1, $post->attachments_count);
        Queue::assertPushed(NotifyFollowersOfPost::class, 1);

        $view = $this->actingAs($this->owner)->getJson("/api/posts/by-ulid/{$post->ulid}")->assertOk();
        $this->assertCount(Post::ATTACHMENT_PAGE_SIZE, $view->json('data.attachments'));
        $this->assertSame(AnnouncementPostService::MAX_BATCH_ITEMS + 1, $view->json('data.attachment_count'));

        $seen = [];
        $lastPage = (int) ceil((AnnouncementPostService::MAX_BATCH_ITEMS + 1) / Post::ATTACHMENT_PAGE_SIZE);
        foreach (range(1, $lastPage) as $page) {
            $response = $this->getJson("/api/posts/by-ulid/{$post->ulid}/attachments?page={$page}")->assertOk();
            $this->assertLessThanOrEqual(Post::ATTACHMENT_PAGE_SIZE, count($response->json('data')));
            $this->assertSame($lastPage, $response->json('meta.last_page'));
            $seen = [...$seen, ...array_column($response->json('data'), 'id')];
        }
        $this->assertSame($items->pluck('id')->all(), $seen);

        $this->getJson("/api/posts/by-ulid/{$post->ulid}/attachments?page=0")->assertUnprocessable();
        $stranger = User::factory()->approved()->create();
        $post->update(['audience' => Audience::SpecificPeople]);
        $this->actingAs($stranger)->getJson("/api/posts/by-ulid/{$post->ulid}/attachments")->assertNotFound();
    }

    public function test_items_grouped_by_time_alone_hold_at_most_the_batch_limit(): void
    {
        $items = collect(range(1, AnnouncementPostService::MAX_BATCH_ITEMS + 1))->map(fn () => $this->item());

        $items->each(fn (Media $item) => $item->approve($this->admin));

        $counts = Post::query()->withCount('attachments')->orderBy('id')->pluck('attachments_count')->all();
        $this->assertSame([AnnouncementPostService::MAX_BATCH_ITEMS, 1], $counts);
    }

    public function test_an_upload_batch_past_the_ceiling_starts_another_update(): void
    {
        $this->assertGreaterThan(AnnouncementPostService::MAX_BATCH_ITEMS, AnnouncementPostService::MAX_UPLOAD_BATCH_ITEMS);
        $batch = (string) Str::uuid();
        $first = $this->item(['upload_batch' => $batch]);
        $first->approve($this->admin);
        $post = Post::query()->sole();
        // Fill the update to its ceiling without approving thousands of rows.
        $rows = collect(range(1, AnnouncementPostService::MAX_UPLOAD_BATCH_ITEMS - 1))
            ->map(fn (int $position) => ['post_id' => $post->id, 'attachable_type' => $first->getMorphClass(), 'attachable_id' => 1_000_000 + $position, 'position' => $position, 'created_at' => now(), 'updated_at' => now()]);
        $rows->chunk(500)->each(fn ($chunk) => DB::table('post_attachments')->insert($chunk->values()->all()));

        $later = $this->item(['upload_batch' => $batch]);
        $later->approve($this->admin);

        $this->assertSame(2, Post::query()->count());
        $this->assertNotSame($post->id, $later->fresh()->announcement_post_id);
    }

    public function test_older_single_item_announcements_are_left_as_they_were(): void
    {
        $legacy = $this->item();
        $post = Post::query()->create([
            'user_id' => $this->owner->id, 'ulid' => (string) Str::ulid(), 'body' => 'Shared new media.',
            'audience' => Audience::Everyone, 'discoverable' => true, 'is_announcement' => true,
        ]);
        $post->attachments()->create(['attachable_type' => $legacy->getMorphClass(), 'attachable_id' => $legacy->id, 'position' => 0]);
        $legacy->forceFill(['canonical_post_id' => $post->id])->saveQuietly();

        $legacy->fresh()->approve($this->admin);
        $newer = $this->item();
        $newer->approve($this->admin);

        $this->assertNull($legacy->fresh()->announcement_post_id);
        $this->assertSame([$legacy->id], $this->shown($post));
        $this->assertSame(2, Post::query()->count());
    }

    public function test_uploads_record_the_batch_they_were_sent_in(): void
    {
        $batch = (string) Str::uuid();
        $this->mock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/put', 'headers' => []]);
            $mock->shouldIgnoreMissing();
        });

        $response = $this->actingAs($this->owner)->postJson('/api/media', [
            'type' => 'photo', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size' => 10,
            'audience' => 'everyone', 'upload_batch' => $batch,
        ]);

        $response->assertCreated();
        $this->assertSame($batch, Media::query()->findOrFail($response->json('data.id'))->upload_batch);
        $this->actingAs($this->owner)->postJson('/api/media', [
            'type' => 'photo', 'filename' => 'b.jpg', 'content_type' => 'image/jpeg', 'size' => 10,
            'audience' => 'everyone', 'upload_batch' => 'not-a-uuid',
        ])->assertUnprocessable()->assertJsonValidationErrors('upload_batch');
    }
}
