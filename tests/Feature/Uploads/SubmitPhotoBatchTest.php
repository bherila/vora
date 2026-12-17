<?php

namespace Tests\Feature\Uploads;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventPhotoVersions;
use App\Services\Media\MediaDuplicateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SubmitPhotoBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['instance.modules.events' => true]);
        $this->owner = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
    }

    private function hash(int $first): string
    {
        return base64_encode(chr($first).str_repeat("\0", 31));
    }

    private function draft(int $first): Media
    {
        return Media::factory()->for($this->owner)->unsubmitted()->create(['perceptual_hash' => $this->hash($first)]);
    }

    private function eventPhoto(int $first, ?User $owner = null, ?Event $event = null): Media
    {
        return Media::factory()->for($owner ?? $this->owner)->create([
            'purpose' => MediaPurpose::Event, 'event_id' => ($event ?? $this->event)->id, 'perceptual_hash' => $this->hash($first),
        ]);
    }

    /** @param list<Media> $photos */
    private function submit(array $photos, bool $event): int
    {
        DB::enableQueryLog();
        try {
            $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
                'request_id' => (string) Str::uuid(), 'upload_batch' => (string) Str::uuid(),
                'media_ulids' => array_column($photos, 'ulid'),
                ...($event ? ['destination' => ['kind' => 'event', 'ulid' => $this->event->ulid]]
                    : ['destination' => ['kind' => 'profile'], 'audience' => 'followers', 'announce' => false]),
            ])->assertOk();

            return collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_starts_with(strtolower($sql), 'select')
                && str_contains($sql, 'perceptual_hash'))->count();
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_event_candidates_follow_submission_order_and_only_include_the_same_owner_and_event(): void
    {
        $this->eventPhoto(0, User::factory()->approved()->create());
        $this->eventPhoto(0, event: Event::create(['name' => 'Other', 'visibility' => 'everyone', 'timezone' => 'UTC']));
        // Lower database ids are submitted later. Each link in the chain
        // differs by four bits and its endpoints differ by eight.
        $last = $this->draft(255);
        $middle = $this->draft(15);
        $root = $this->draft(0);
        $same = $this->draft(255);
        $this->assertSame(2, $this->submit([$root, $middle, $last, $same], true));
        $this->assertNull($root->fresh()->photo_group_ulid);
        foreach ([$middle, $last, $same] as $version) {
            $this->assertSame($root->ulid, $version->fresh()->photo_group_ulid);
        }
    }

    public function test_grouped_exact_match_outranks_an_older_ungrouped_copy_and_near_ties_choose_oldest(): void
    {
        $old = $this->eventPhoto(0);
        $root = $this->eventPhoto(255);
        $this->eventPhoto(0)->forceFill(['photo_group_ulid' => $root->ulid])->save();
        $exact = $this->eventPhoto(0);
        $near = $this->eventPhoto(15);
        app(EventPhotoVersions::class)->groupSubmittedPhotos([$exact, $near]);
        $this->assertSame($root->ulid, $exact->fresh()->photo_group_ulid);
        $this->assertSame($old->ulid, $near->fresh()->photo_group_ulid);
    }

    public function test_profile_sees_later_drafts_and_counts_the_window_after_excluding_self(): void
    {
        config(['media.duplicate_candidate_limit' => 2]);
        $first = $this->draft(0);
        $second = $this->draft(1);
        $third = $this->draft(0);
        $last = $this->draft(1);
        $this->eventPhoto(0);
        Media::factory()->create(['perceptual_hash' => $this->hash(0)]);
        $this->assertSame(1, $this->submit([$first, $second, $third, $last], false));
        $this->assertSame($third->id, $first->fresh()->duplicate_of_media_id);
        $this->assertSame($last->id, $second->fresh()->duplicate_of_media_id);
        // For the third photo only the second and fourth are candidates.
        $this->assertSame($second->id, $third->fresh()->duplicate_of_media_id);
        $this->assertSame($second->id, $last->fresh()->duplicate_of_media_id);
    }

    public function test_bad_hashes_still_consume_the_candidate_budget_and_existing_flags_survive(): void
    {
        config(['media.duplicate_candidate_limit' => 1]);
        $old = $this->draft(0);
        $flagged = $this->draft(0);
        $flagged->forceFill(['duplicate_of_media_id' => $old->id])->save();
        $this->draft(0)->forceFill(['perceptual_hash' => 'invalid!'])->save();
        $fresh = $this->draft(0);
        app(MediaDuplicateService::class)->flagSubmittedDuplicates([$flagged, $fresh]);
        $this->assertNull($fresh->fresh()->duplicate_of_media_id);
        $this->assertSame($old->id, $flagged->fresh()->duplicate_of_media_id);
    }
}
