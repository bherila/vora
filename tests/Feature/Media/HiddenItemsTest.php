<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Block;
use App\Models\Character;
use App\Models\Event;
use App\Models\Favorite;
use App\Models\Media;
use App\Models\MediaHide;
use App\Models\Post;
use App\Models\PostAttachment;
use App\Models\User;
use App\Services\Events\EventPhotoVersions;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/** Hide, Unhide and the Hidden items list: docs/media/hidden-items.md. */
class HiddenItemsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $viewer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.favorites' => true]);
        User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create(['display_name' => 'Ada']);
        $this->viewer = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Reunion', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
    }

    /** @param array<string, mixed> $attributes */
    private function eventPhoto(array $attributes = [], int $width = 1000): Media
    {
        $media = Media::factory()->for($this->owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id,
            'discoverable' => false, 'announce_on_approval' => false, ...$attributes,
        ]);
        $media->forceFill(EventPhotoVersions::metadataAttributes(['width' => $width, 'height' => $width]))->save();

        return $media;
    }

    /** @return array{0: Media, 1: Media, 2: Media} three versions of one photo, best first */
    private function versions(): array
    {
        $group = (string) Str::ulid();

        return [
            $this->eventPhoto(['curated_group_ulid' => $group], 3000),
            $this->eventPhoto(['curated_group_ulid' => $group], 2000),
            $this->eventPhoto(['curated_group_ulid' => $group], 1000),
        ];
    }

    private function hide(Media $media, string $scope = 'photo', ?User $viewer = null): TestResponse
    {
        return $this->actingAs($viewer ?? $this->viewer)->postJson('/api/hidden-items', ['media' => $media->ulid, 'scope' => $scope]);
    }

    /** @param list<Media> $media */
    private function hideSelection(array $media, ?User $viewer = null): TestResponse
    {
        return $this->actingAs($viewer ?? $this->viewer)->postJson('/api/hidden-items/bulk', ['ulids' => array_column($media, 'ulid')]);
    }

    /** @return list<string> */
    private function gallery(?User $viewer = null): array
    {
        return $this->actingAs($viewer ?? $this->viewer)->getJson('/api/events/media')->assertOk()->json('data.*.ulid');
    }

    /** @return array<string, mixed> */
    private function details(Media $media): array
    {
        return $this->actingAs($this->viewer)->getJson('/api/events/media/'.$media->ulid)->assertOk()->json('data');
    }

    public function test_a_hidden_photo_leaves_only_this_viewers_gallery_and_comes_back(): void
    {
        $hidden = $this->eventPhoto();
        $other = $this->eventPhoto();

        $set = $this->hide($hidden)->assertCreated()->assertJsonPath('data.whole_photo', true)->assertJsonPath('data.next_ulid', null)->json('data.ulid');

        $this->assertSame([$other->ulid], $this->gallery());
        $this->assertEqualsCanonicalizing([$hidden->ulid, $other->ulid], $this->gallery($this->owner));
        $this->assertEqualsCanonicalizing([$hidden->ulid, $other->ulid], $this->gallery(User::findOrFail(100)));
        // A link still opens it, and says it is hidden.
        $this->assertSame(['ulid' => $set, 'whole_photo' => true, 'next_ulid' => null], $this->details($hidden)['viewer_hidden']);
        $this->assertNull($this->details($other)['viewer_hidden']);

        $this->actingAs($this->viewer)->deleteJson("/api/hidden-items/{$set}")->assertOk();
        $this->deleteJson("/api/hidden-items/{$set}")->assertOk();
        $this->assertCount(2, $this->gallery());
    }

    public function test_hiding_twice_is_one_hide(): void
    {
        $photo = $this->eventPhoto();
        $first = $this->hide($photo)->json('data.ulid');
        $this->hide($photo)->assertCreated()->assertJsonPath('data.ulid', $first);
        $this->assertSame(1, MediaHide::query()->count());
    }

    public function test_hiding_one_version_gives_the_card_to_the_next_best_version(): void
    {
        [$best, $second, $third] = $this->versions();
        $this->assertSame([$best->ulid], $this->gallery());

        $this->hide($best, 'version')->assertCreated()->assertJsonPath('data.whole_photo', false)->assertJsonPath('data.next_ulid', $second->ulid);

        $this->getJson('/api/events/media')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $second->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 2);
        $this->assertSame([$second->ulid, $third->ulid], $this->getJson("/api/events/media/{$second->ulid}/variants")->assertOk()->json('data.*.ulid'));
        $details = $this->details($second);
        $this->assertNull($details['viewer_hidden']);
        $this->assertSame(1, $details['hidden_version_count']);
        $this->assertSame($second->ulid, $this->details($best)['viewer_hidden']['next_ulid']);
    }

    public function test_hiding_all_versions_covers_one_added_later_and_one_taken_out(): void
    {
        [$best, $second, $third] = $this->versions();
        $set = $this->hide($second)->assertCreated()->json('data.ulid');
        $this->assertSame([], $this->gallery());

        $late = $this->eventPhoto(['curated_group_ulid' => $best->curated_group_ulid], 4000);
        $this->assertSame([], $this->gallery());
        $this->assertSame($set, $this->details($late)['viewer_hidden']['ulid']);

        $third->forceFill(['curated_group_ulid' => (string) Str::ulid()])->save();
        $this->assertSame([], $this->gallery());

        // The list keeps one entry, showing the version that was open.
        $this->getJson('/api/hidden-items')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $set)->assertJsonPath('data.0.versions', 3)
            ->assertJsonPath('data.0.whole_photo', true)->assertJsonPath('data.0.media.ulid', $second->ulid);

        // One that only joined later was never theirs to hide: ungrouped, it is another photo.
        $late->forceFill(['curated_group_ulid' => (string) Str::ulid()])->save();
        $this->assertSame([$late->ulid], $this->gallery());

        $this->deleteJson("/api/hidden-items/{$set}")->assertOk();
        $this->assertEqualsCanonicalizing([$late->ulid, $best->ulid, $third->ulid], $this->gallery());
    }

    public function test_undoing_all_versions_keeps_one_hidden_before(): void
    {
        [$best, $second] = $this->versions();
        $this->hide($best, 'version');
        $set = $this->hide($second)->assertCreated()->json('data.ulid');
        $this->deleteJson("/api/hidden-items/{$set}")->assertOk()->assertJsonPath('data.still_hidden', null);
        $this->assertSame([$second->ulid], $this->gallery());
    }

    public function test_hiding_the_whole_photo_from_a_version_hidden_before_keeps_the_two_apart(): void
    {
        [$best, $second] = $this->versions();
        $first = $this->hide($best, 'version')->json('data.ulid');
        // Another tab still shows that version, and hides them all from there.
        $whole = $this->hide($best)->assertCreated()->assertJsonPath('data.whole_photo', true)->json('data.ulid');
        $this->assertNotSame($first, $whole);
        $this->assertSame([], $this->gallery());

        $this->deleteJson("/api/hidden-items/{$whole}")->assertOk();
        $this->assertSame([$second->ulid], $this->gallery());
    }

    public function test_hiding_the_whole_photo_when_every_version_was_hidden_covers_later_ones(): void
    {
        $versions = $this->versions();
        foreach ($versions as $version) {
            $this->hide($version, 'version')->assertCreated();
        }
        $this->hide($versions[0])->assertCreated()->assertJsonPath('data.whole_photo', true);
        $this->eventPhoto(['curated_group_ulid' => $versions[0]->curated_group_ulid], 4000);
        $this->assertSame([], $this->gallery());
    }

    public function test_unhiding_says_when_another_hide_still_covers_the_item(): void
    {
        [$best, $second] = $this->versions();
        $one = $this->hide($best, 'version')->json('data.ulid');
        $whole = $this->hide($second)->json('data.ulid');

        $this->deleteJson("/api/hidden-items/{$one}")->assertOk()
            ->assertJsonPath('data.still_hidden', ['ulid' => $whole, 'whole_photo' => true]);
        $this->assertSame([], $this->gallery());
        $this->deleteJson("/api/hidden-items/{$whole}")->assertOk()->assertJsonPath('data.still_hidden', null);
        $this->assertSame([$best->ulid], $this->gallery());
    }

    public function test_versions_the_app_grouped_by_itself_are_hidden_together(): void
    {
        $root = $this->eventPhoto([], 1000);
        $this->eventPhoto(['photo_group_ulid' => $root->ulid], 2000);
        $verified = (string) Str::ulid();
        $one = $this->eventPhoto(['version_group_ulid' => $verified], 1000);
        $this->eventPhoto(['version_group_ulid' => $verified], 2000);
        $this->assertCount(2, $this->gallery());

        $this->hide($root);
        $this->assertCount(1, $this->gallery());
        $this->hide($one);
        $this->assertSame([], $this->gallery());
        // Both joined afterwards.
        $this->eventPhoto(['photo_group_ulid' => $root->ulid], 3000);
        $this->eventPhoto(['version_group_ulid' => $verified], 3000);
        $this->assertSame([], $this->gallery());
    }

    public function test_a_viewers_own_version_stays_and_own_uploads_cannot_be_hidden(): void
    {
        [$best] = $this->versions();
        $mine = $this->eventPhoto(['user_id' => $this->viewer->id, 'curated_group_ulid' => $best->curated_group_ulid], 500);

        $this->hide($best)->assertCreated()->assertJsonPath('data.next_ulid', $mine->ulid);
        $this->assertSame([$mine->ulid], $this->gallery());
        $this->assertNull($this->details($mine)['viewer_hidden']);
        $this->hide($mine)->assertUnprocessable();
    }

    public function test_only_an_item_the_viewer_can_see_can_be_hidden(): void
    {
        $private = $this->event->replicate(['ulid']);
        $private->forceFill(['ulid' => (string) Str::ulid(), 'name' => 'Private', 'visibility' => 'specific'])->save();
        $unseen = $this->eventPhoto(['event_id' => $private->id]);
        $this->hide($unseen)->assertNotFound();
        $pending = $this->eventPhoto(['moderation_status' => ModerationStatus::Pending]);
        $this->hide($pending)->assertNotFound();
        $this->actingAs($this->viewer)->postJson('/api/hidden-items', ['media' => (string) Str::ulid(), 'scope' => 'photo'])->assertNotFound();
        $this->postJson('/api/hidden-items', ['media' => 'x', 'scope' => 'everyone'])->assertUnprocessable()->assertJsonValidationErrors(['media', 'scope']);
        $this->assertSame(0, MediaHide::query()->count());
    }

    public function test_a_selection_is_hidden_for_this_viewer_only_and_undone_at_once(): void
    {
        $photo = $this->eventPhoto();
        $video = $this->eventPhoto(['type' => 'video', 'mime_type' => 'video/mp4']);
        $kept = $this->eventPhoto();
        $before = $this->eventPhoto();
        $this->hide($before)->assertCreated();

        $hides = $this->hideSelection([$photo, $video])->assertCreated()->assertJsonPath('data.hidden', 2)
            ->assertJsonCount(2, 'data.hides')->json('data.hides');

        $this->assertSame([$kept->ulid], $this->gallery());
        $this->assertCount(4, $this->gallery($this->owner));
        $this->assertCount(4, $this->gallery(User::findOrFail(100)));
        // Each has its own entry in the list, so one can come back alone.
        $this->actingAs($this->viewer)->getJson('/api/hidden-items')->assertJsonCount(3, 'data');

        // Another person naming the hides changes nothing.
        $this->actingAs($this->owner)->deleteJson('/api/hidden-items/bulk', ['hides' => $hides])->assertOk();
        $this->assertSame([$kept->ulid], $this->gallery());

        $this->deleteJson('/api/hidden-items/bulk', ['hides' => $hides])->assertOk();
        $this->assertEqualsCanonicalizing([$photo->ulid, $video->ulid, $kept->ulid], $this->gallery());
        $this->assertNotNull($this->details($before)['viewer_hidden']);
    }

    public function test_a_selection_covers_every_version_and_keeps_the_viewers_own(): void
    {
        [$best, $second] = $this->versions();
        [$other] = $this->versions();
        $mine = $this->eventPhoto(['user_id' => $this->viewer->id, 'curated_group_ulid' => $other->curated_group_ulid], 500);
        $single = $this->eventPhoto();

        // Two versions of one photo are one hide.
        $hides = $this->hideSelection([$best, $second, $other, $single])->assertCreated()
            ->assertJsonPath('data.hidden', 4)->assertJsonCount(3, 'data.hides')->json('data.hides');
        $this->assertSame([$mine->ulid], $this->gallery());
        $late = $this->eventPhoto(['curated_group_ulid' => $best->curated_group_ulid], 4000);
        $this->assertSame([$mine->ulid], $this->gallery());

        $this->deleteJson('/api/hidden-items/bulk', ['hides' => $hides])->assertOk();
        $this->assertSame(0, MediaHide::query()->count());
        $this->assertEqualsCanonicalizing([$late->ulid, $other->ulid, $single->ulid], $this->gallery());
    }

    public function test_a_selection_leaves_out_own_uploads_and_what_the_viewer_cannot_see(): void
    {
        $photo = $this->eventPhoto();
        $mine = $this->eventPhoto(['user_id' => $this->viewer->id]);
        $pending = $this->eventPhoto(['moderation_status' => ModerationStatus::Pending]);

        $this->hideSelection([$photo, $mine, $pending])->assertCreated()->assertJsonPath('data.hidden', 1)->assertJsonCount(1, 'data.hides');
        $this->assertSame([$photo->id], MediaHide::query()->pluck('media_id')->all());
        $this->assertSame([$mine->ulid], $this->gallery());

        $this->hideSelection([$mine])->assertUnprocessable()->assertJsonPath('message', 'You can’t hide your own uploads.');
        $this->hideSelection([$pending])->assertNotFound();
        $this->assertSame(1, MediaHide::query()->count());
    }

    public function test_a_selection_is_bounded_and_needs_an_approved_account(): void
    {
        $this->actingAs($this->viewer);
        $ulids = array_map(fn (): string => (string) Str::ulid(), range(1, 101));
        foreach (['post' => 'ulids', 'delete' => 'hides'] as $method => $field) {
            $this->json($method, '/api/hidden-items/bulk', [$field => $ulids])->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->json($method, '/api/hidden-items/bulk', [$field => []])->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->json($method, '/api/hidden-items/bulk', [$field => ['x']])->assertUnprocessable()->assertJsonValidationErrors($field.'.0');
        }
        $photo = $this->eventPhoto();
        $this->hideSelection([$photo], User::factory()->create(['approved_at' => null]))->assertForbidden();
        $this->assertSame(0, MediaHide::query()->count());
    }

    public function test_a_person_reaches_only_their_own_hides(): void
    {
        $photo = $this->eventPhoto();
        $set = $this->hide($photo)->json('data.ulid');
        $other = User::factory()->approved()->create();
        $this->actingAs($other)->deleteJson("/api/hidden-items/{$set}")->assertOk();
        $this->getJson('/api/hidden-items')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame([], $this->gallery());
        $this->actingAs(User::factory()->create(['approved_at' => null]))->getJson('/api/hidden-items')->assertForbidden();
    }

    public function test_the_list_drops_what_the_viewer_can_no_longer_open_and_the_hide_survives(): void
    {
        $photo = $this->eventPhoto(['title' => 'Porch']);
        $this->hide($photo);
        $this->getJson('/api/hidden-items')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.media.title', 'Porch')->assertJsonPath('data.0.media.uploader', 'Ada')
            ->assertJsonPath('data.0.media.event.name', 'Reunion')->assertJsonPath('data.0.media.href', '/events?media='.$photo->ulid);

        $this->event->update(['visibility' => 'specific']);
        $this->getJson('/api/hidden-items')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->event->update(['visibility' => 'everyone']);
        $this->getJson('/api/hidden-items')->assertJsonCount(1, 'data');
        $this->assertSame([], $this->gallery());

        $gallery = Media::factory()->for($this->owner)->approved()->create();
        $this->hide($gallery)->assertCreated();
        Block::query()->create(['blocker_id' => $this->owner->id, 'blocked_user_id' => $this->viewer->id]);
        $this->assertNotContains($gallery->ulid, $this->getJson('/api/hidden-items')->json('data.*.media.ulid'));
    }

    public function test_the_list_names_the_persona_and_never_its_account(): void
    {
        $persona = Character::factory()->for($this->owner)->create(['display_name' => 'Kira', 'is_linked' => false]);
        $media = Media::factory()->for($this->owner)->approved()->create(['character_id' => $persona->id, 'title' => null]);
        $this->hide($media)->assertCreated();
        $response = $this->getJson('/api/hidden-items')->assertOk()->assertJsonPath('data.0.media.uploader', 'Kira');
        $this->assertStringNotContainsString('Ada', $response->getContent());
    }

    public function test_explore_profiles_and_favorites_leave_out_hidden_media(): void
    {
        $hidden = Media::factory()->for($this->owner)->approved()->create();
        $kept = Media::factory()->for($this->owner)->approved()->create();
        foreach ([$hidden, $kept] as $media) {
            Favorite::query()->create(['user_id' => $this->viewer->id, 'favoritable_type' => $media->getMorphClass(), 'favoritable_id' => $media->id]);
        }
        $this->hide($hidden)->assertCreated();

        $this->assertSame([$kept->id], $this->getJson('/api/explore')->assertOk()->json('data.*.id'));
        $this->assertSame([$kept->id], $this->getJson("/api/users/{$this->owner->id}/media")->assertOk()->json('data.*.id'));
        $favorites = $this->getJson("/api/users/{$this->viewer->id}/favorites")->assertOk()->getContent();
        $this->assertStringContainsString($kept->ulid, $favorites);
        $this->assertStringNotContainsString($hidden->ulid, $favorites);
        // Everyone else, the uploader included, sees both.
        $this->actingAs(User::factory()->approved()->create())->getJson('/api/explore')->assertJsonCount(2, 'data');
        $this->actingAs($this->owner)->getJson("/api/users/{$this->owner->id}/media")->assertJsonCount(2, 'data');
    }

    public function test_posts_lose_the_hidden_attachment_and_an_empty_update_leaves_the_feed(): void
    {
        $hidden = Media::factory()->for($this->owner)->approved()->create();
        $kept = Media::factory()->for($this->owner)->approved()->create();
        $post = function (array $attachments, bool $announcement): Post {
            $post = Post::factory()->for($this->owner)->approved()->audience(Audience::Everyone)->create();
            $post->forceFill(['is_announcement' => $announcement])->save();
            foreach ($attachments as $position => $media) {
                PostAttachment::query()->create(['post_id' => $post->id, 'attachable_type' => $media->getMorphClass(), 'attachable_id' => $media->id, 'position' => $position]);
            }

            return $post;
        };
        $written = $post([$hidden, $kept], false);
        $update = $post([$hidden], true);
        $mixed = $post([$hidden, $kept], true);
        $this->hide($hidden)->assertCreated();

        $feed = collect($this->getJson('/api/feed?scope=mixed')->assertOk()->json('data'))->keyBy('ulid');
        $this->assertEqualsCanonicalizing([$written->ulid, $mixed->ulid], $feed->keys()->all());
        $this->assertCount(1, $feed[$written->ulid]['attachments']);
        $this->assertStringNotContainsString($hidden->ulid, json_encode($feed));
        $this->assertCount(1, $this->getJson("/api/posts/by-ulid/{$mixed->ulid}/attachments")->assertOk()->json('data'));
        $theirs = $this->actingAs(User::factory()->approved()->create())->getJson('/api/feed?scope=mixed')->json('data.*.ulid');
        $this->assertContains($update->ulid, $theirs);
    }

    public function test_the_review_queue_ignores_the_reviewers_own_hides(): void
    {
        $admin = User::findOrFail(100);
        $photo = $this->eventPhoto();
        $this->hide($photo, viewer: $admin)->assertCreated();
        $photo->forceFill(['moderation_status' => ModerationStatus::Pending])->save();
        $this->assertContains($photo->ulid, $this->actingAs($admin)->getJson('/api/events/media?review=1')->assertOk()->json('data.*.ulid'));
    }

    public function test_the_media_page_the_menu_settings_and_the_export_know_about_hides(): void
    {
        $media = Media::factory()->for($this->owner)->approved()->create();
        $set = $this->hide($media)->json('data.ulid');
        $page = $this->get("/m/{$media->ulid}")->assertOk()->getContent();
        $this->assertStringContainsString('"viewer_hidden":{"ulid":"'.$set.'","whole_photo":true}', $page);
        $this->assertStringContainsString('"can_hide":true', $page);
        $this->get('/me/hidden')->assertOk()->assertSee('id="hidden-items"', false)->assertSee('Hidden items');
        $this->assertStringContainsString('"hidden_item_count":1', $this->get('/user/settings')->assertOk()->getContent());
        $this->assertStringContainsString($media->ulid, $this->get('/api/account/export')->assertOk()->getContent());
        $this->actingAs($this->owner);
        $this->assertStringContainsString('"can_hide":false', $this->get("/m/{$media->ulid}")->assertOk()->getContent());
    }

    public function test_the_list_does_not_query_per_item(): void
    {
        $count = function (int $items): int {
            foreach (range(1, $items) as $ignored) {
                $this->hide($this->eventPhoto())->assertCreated();
            }
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->getJson('/api/hidden-items')->assertOk();

            return $queries;
        };
        $few = $count(2);
        $total = $count(6);
        $this->assertSame($few, $total);
    }
}
