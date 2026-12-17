<?php

namespace Tests\Feature\Uploads;

use App\Enums\Audience;
use App\Enums\ModerationStatus;
use App\Jobs\NotifyFollowersOfPost;
use App\Models\Character;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Services\Post\AnnouncementPostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SubmitAnnouncementBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private string $batch;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = User::factory()->approved()->create();
        $this->batch = (string) Str::uuid();
    }

    /** @return list<Media> */
    private function drafts(int $count): array
    {
        return Media::factory()->for($this->owner)->approved()->unsubmitted()
            ->count($count)->create(['upload_batch' => $this->batch])->all();
    }

    private function publish(Media $media, Audience $audience = Audience::Everyone): void
    {
        $media->forceFill([
            'submitted_at' => now(), 'announce_on_approval' => true, 'audience' => $audience,
        ])->save();
    }

    /** @param list<Media> $items */
    private function submit(array $items): void
    {
        app(AnnouncementPostService::class)->duringSubmit($items, function () use ($items): void {
            foreach ($items as $item) {
                $this->publish($item);
            }
        });
    }

    public function test_drafts_join_an_existing_update_in_submit_order_with_one_attachment_insert_and_one_notification(): void
    {
        [$first] = $this->drafts(1);
        $this->submit([$first]);
        $post = Post::query()->sole();
        $this->assertSame($post->id, $first->fresh()->canonical_post_id);

        $drafts = array_reverse($this->drafts(30));
        DB::enableQueryLog();
        $this->submit($drafts);
        $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($sql) => strtolower(str_replace(['"', '`'], '', $sql)));
        DB::disableQueryLog();
        $this->assertCount(1, $queries->filter(fn ($sql) => str_starts_with($sql, 'insert into post_attachments ')));
        $this->assertCount(1, $queries->filter(fn ($sql) => str_contains($sql, 'holds_same_batch')));
        $this->assertCount(1, $queries->filter(fn ($sql) => str_contains($sql, 'from post_comments ')));
        $this->assertSame([$first->id, ...array_column($drafts, 'id')], $post->attachments()->pluck('attachable_id')->all());
        $this->assertSame(range(0, 30), $post->attachments()->pluck('position')->all());
        $this->assertSame(31, Media::where('announcement_post_id', $post->id)->whereNull('canonical_post_id')->count());
        Queue::assertPushed(NotifyFollowersOfPost::class, 1);
    }

    public function test_final_specific_grants_and_identity_split_the_batch_and_pending_items_wait(): void
    {
        $reader = User::factory()->approved()->create();
        $character = Character::factory()->for($this->owner)->create();
        $drafts = $this->drafts(5);
        [$one, $two, $private, $persona, $pending] = $drafts;
        $one->load('audienceMembers');
        $pending->moderation_status = ModerationStatus::Pending;
        $persona->character_id = $character->id;
        app(AnnouncementPostService::class)->duringSubmit($drafts, function () use ($drafts, $private, $reader): void {
            foreach ($drafts as $item) {
                $this->publish($item, Audience::SpecificPeople);
                $item->syncAudienceMembers($item === $private ? [] : [$reader->id]);
            }
            $this->assertSame(0, Post::count());
        });

        $post = Post::findOrFail($one->fresh()->announcement_post_id);
        $this->assertSame([$one->id, $two->id], $post->attachments()->pluck('attachable_id')->all());
        $this->assertSame([$reader->id], $post->audienceMembers()->pluck('user_id')->all());
        $this->assertSame(0, Post::findOrFail($private->fresh()->announcement_post_id)->audienceMembers()->count());
        $this->assertSame($character->id, Post::findOrFail($persona->fresh()->announcement_post_id)->character_id);
        $this->assertNull($pending->fresh()->announcement_post_id);
        Queue::assertPushed(NotifyFollowersOfPost::class, 3);
    }

    public function test_a_discussed_item_keeps_its_post_and_a_full_update_splits_at_the_upload_cap(): void
    {
        [$first, $second] = $this->drafts(2);
        $this->submit([$first]);
        $discussion = Post::query()->sole();
        $discussion->comments()->create(['user_id' => $this->owner->id, 'body' => 'A comment on the first photo']);
        $this->submit([$second]);
        $post = Post::findOrFail($second->fresh()->announcement_post_id);
        $this->assertNotSame($discussion->id, $post->id);
        $limit = AnnouncementPostService::MAX_UPLOAD_BATCH_ITEMS;
        $rows = collect(range(1, $limit - 2))->map(fn (int $index) => [
            'post_id' => $post->id, 'attachable_type' => $second->getMorphClass(),
            'attachable_id' => 1_000_000 + $index, 'position' => $index,
        ]);
        $rows->chunk(200)->each(fn ($chunk) => DB::table('post_attachments')->insert($chunk->values()->all()));
        $drafts = $this->drafts(3);
        $this->submit($drafts);
        $this->assertSame($discussion->id, $first->fresh()->canonical_post_id);
        $this->assertSame(1, $discussion->attachments()->count());
        $this->assertSame($limit, $post->attachments()->count());
        $this->assertSame($post->id, $drafts[0]->fresh()->announcement_post_id);
        $this->assertSame(2, Post::findOrFail($drafts[1]->fresh()->announcement_post_id)->attachments()->count());
        Queue::assertPushed(NotifyFollowersOfPost::class, 3);
    }

    public function test_unrelated_instances_are_immediate_and_an_exception_never_leaks_deferred_events(): void
    {
        [$deferred, $other] = $this->drafts(2);
        try {
            app(AnnouncementPostService::class)->duringSubmit([$deferred], function () use ($deferred, $other): void {
                $this->publish($deferred);
                $this->publish($other);
                $this->assertSame([$other->id], Post::query()->sole()->attachments()->pluck('attachable_id')->all());
                throw new \RuntimeException('Submit failed');
            });
            $this->fail('Submit exceptions should propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Submit failed', $e->getMessage());
        }
        $this->assertNull($deferred->fresh()->announcement_post_id);
        $deferred->forceFill(['title' => 'Edited'])->save();
        $this->assertSame(2, Post::query()->sole()->attachments()->count());
    }
}
