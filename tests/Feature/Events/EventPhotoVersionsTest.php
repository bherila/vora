<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Models\Block;
use App\Models\Event;
use App\Models\Favorite;
use App\Models\Media;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Events\EventPhotoVersions;
use App\Services\FileStorageService;
use App\Services\Library\LibraryService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\PhotoVersionGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Unit\Support\RecolourMatchTest;

class EventPhotoVersionsTest extends TestCase
{
    use RefreshDatabase;

    private const ORGANIZE = '/api/events/media/organize';

    private function applyEdit(User $actor, array $params, int $count): void
    {
        $token = $this->actingAs($actor)->postJson(self::ORGANIZE, $params)->assertOk()->assertJsonPath('data.count', $count)->json('data.confirmation');
        $this->postJson(self::ORGANIZE, $params + ['confirmation' => $token])->assertOk();
    }

    public function test_a_manual_group_is_independent_of_verification_and_visibility_and_can_be_split(): void
    {
        $one = $this->photo();
        $two = $this->photo();
        $body = ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$one->ulid, $two->ulid], 'cover' => $two->ulid];
        $this->actingAs($this->viewer)->postJson(self::ORGANIZE, $body)->assertConflict();
        $this->actingAs($this->owner)->postJson(self::ORGANIZE, [...$body, 'cover' => (string) Str::ulid()])->assertUnprocessable();
        $this->applyEdit($this->owner, $body, 2);
        $this->assertSame($one->object_key, $one->fresh()->object_key);
        $this->assertNotNull($two->fresh()->curated_group_ulid);
        $this->assertNull($two->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $two->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 2);
        $two->delete();
        $this->getJson('/api/events/media')->assertJsonPath('data.0.ulid', $one->ulid)->assertJsonPath('data.0.photo_versions', null);
        $two->restore();
        $this->applyEdit($this->owner, ['action' => 'separate', 'files' => [$two->ulid], 'event' => $this->event->ulid], 1);
        $this->getJson('/api/events/media')->assertJsonCount(2, 'data');
    }

    public function test_ungroup_separates_several_versions_in_one_request_and_keeps_the_rest_together(): void
    {
        $root = $this->photo();
        [$one, $two, $three] = [$this->photo(['photo_group_ulid' => $root->ulid]), $this->photo(['photo_group_ulid' => $root->ulid]), $this->photo(['photo_group_ulid' => $root->ulid])];
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertJsonCount(1, 'data')->assertJsonPath('data.0.photo_versions.visible_count', 4);

        $this->applyEdit($this->owner, ['action' => 'separate', 'event' => $this->event->ulid, 'files' => [$one->ulid, $three->ulid]], 2);

        $separated = Media::whereKey([$one->id, $three->id])->pluck('curated_group_ulid');
        $this->assertCount(2, $separated->filter()->unique(), 'each version taken out becomes its own photo');
        $this->assertNull($two->fresh()->curated_group_ulid);
        $this->assertNull($root->fresh()->curated_group_ulid);
        $this->assertSame($one->object_key, $one->fresh()->object_key);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertJsonCount(3, 'data');
        $this->getJson('/api/events/media/'.$root->ulid.'/variants')->assertJsonCount(2, 'data');
    }

    public function test_ungroup_refuses_a_selection_with_another_uploaders_version_as_a_whole_unless_an_admin_asks(): void
    {
        $mine = $this->photo();
        $theirs = $this->photo(['user_id' => $this->viewer->id]);
        $cover = $this->photo();
        $admin = User::findOrFail(100);
        $this->applyEdit($admin, ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$mine->ulid, $theirs->ulid, $cover->ulid], 'cover' => $cover->ulid], 3);
        $group = $cover->fresh()->curated_group_ulid;
        $body = ['action' => 'separate', 'event' => $this->event->ulid, 'files' => [$mine->ulid, $theirs->ulid]];

        $this->actingAs($this->owner)->postJson(self::ORGANIZE, $body)->assertConflict();
        $this->actingAs($this->viewer)->postJson(self::ORGANIZE, $body)->assertConflict();
        $this->assertSame([$group, $group], [$mine->fresh()->curated_group_ulid, $theirs->fresh()->curated_group_ulid]);

        $this->applyEdit($this->owner, [...$body, 'files' => [$mine->ulid]], 1);
        $this->applyEdit($admin, [...$body, 'files' => [$theirs->ulid]], 1);
        $this->assertCount(3, Media::whereKey([$mine->id, $theirs->id, $cover->id])->pluck('curated_group_ulid')->unique());
    }

    public function test_ungroup_takes_between_one_and_fifty_versions(): void
    {
        $ulids = fn (int $count): array => array_map(fn (): string => (string) Str::ulid(), range(1, $count));
        $body = ['action' => 'separate', 'event' => $this->event->ulid];
        $this->actingAs($this->owner)->postJson(self::ORGANIZE, [...$body, 'files' => $ulids(51)])->assertUnprocessable()->assertJsonValidationErrors('files');
        // Fifty pass validation; these name no photo, so the selection is refused.
        $this->postJson(self::ORGANIZE, [...$body, 'files' => $ulids(50)])->assertConflict();
        $this->postJson(self::ORGANIZE, [...$body, 'files' => []])->assertUnprocessable()->assertJsonValidationErrors('files');
    }

    public function test_ungroup_applies_all_or_nothing(): void
    {
        $root = $this->photo();
        $one = $this->photo(['photo_group_ulid' => $root->ulid]);
        $two = $this->photo(['photo_group_ulid' => $root->ulid]);
        $body = ['action' => 'separate', 'event' => $this->event->ulid, 'files' => [$one->ulid, $two->ulid]];

        // A version that leaves the group between preview and confirmation refuses the whole change.
        $token = $this->actingAs($this->owner)->postJson(self::ORGANIZE, $body)->assertOk()->json('data.confirmation');
        $two->delete();
        $this->postJson(self::ORGANIZE, [...$body, 'confirmation' => $token])->assertConflict();
        $this->assertNull($one->fresh()->curated_group_ulid);
        $two->restore();

        // A failure part way through rolls back the versions already taken out.
        $token = $this->postJson(self::ORGANIZE, $body)->assertOk()->assertJsonPath('data.count', 2)->json('data.confirmation');
        $updates = 0;
        DB::listen(function ($query) use (&$updates): void {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'curated_group_ulid') && ++$updates === 2) {
                throw new \RuntimeException('Simulated failure after the first version.');
            }
        });
        $this->postJson(self::ORGANIZE, [...$body, 'confirmation' => $token])->assertServerError();
        $this->assertSame(2, $updates);
        $this->assertSame([null, null], [$one->fresh()->curated_group_ulid, $two->fresh()->curated_group_ulid]);
    }

    public function test_admin_can_group_across_uploaders_but_never_across_events(): void
    {
        $one = $this->photo();
        $two = $this->photo(['user_id' => $this->viewer->id]);
        $other = Event::create(['name' => 'Dinner', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $away = $this->photo(['event_id' => $other->id]);
        $body = ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$one->ulid, $two->ulid], 'cover' => $two->ulid];
        $this->actingAs($this->owner)->postJson(self::ORGANIZE, $body)->assertConflict();
        $admin = User::findOrFail(100);
        $this->actingAs($admin)->postJson(self::ORGANIZE, [...$body, 'files' => [$one->ulid, $away->ulid]])->assertConflict();
        $this->applyEdit($admin, $body, 2);
        $this->actingAs($this->owner)->getJson('/api/events/media?attendee_id='.$this->owner->id.'&event_ulid='.$this->event->ulid)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $one->ulid);
        $this->getJson('/api/events/media/'.$one->ulid.'/variants')->assertJsonPath('preferred_ulid', $two->ulid)->assertJsonCount(2, 'data');
    }

    public function test_merging_a_group_with_another_photo_takes_every_version_of_the_group(): void
    {
        $one = $this->photo();
        $two = $this->photo();
        $three = $this->photo();
        $this->applyEdit($this->owner, ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$one->ulid, $two->ulid], 'cover' => $two->ulid], 2);
        $body = ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$two->ulid, $three->ulid], 'cover' => $three->ulid];
        $this->actingAs($this->owner)->postJson(self::ORGANIZE, $body)->assertOk()->assertJsonPath('data.cards', 2)->assertJsonPath('data.count', 3);
        $this->applyEdit($this->owner, $body, 3);
        $groups = Media::whereKey([$one->id, $two->id, $three->id])->pluck('curated_group_ulid')->unique();
        $this->assertCount(1, $groups);
        $this->assertTrue((bool) $three->fresh()->version_cover);
        $this->assertFalse((bool) $two->fresh()->version_cover);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $three->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 3);
    }

    public function test_merging_several_automatic_groups_keeps_every_version_and_refuses_a_single_group(): void
    {
        $first = $this->photo();
        $firstCopy = $this->photo(['photo_group_ulid' => $first->ulid]);
        $second = $this->photo();
        $secondCopy = $this->photo(['photo_group_ulid' => $second->ulid]);
        $this->actingAs($this->owner)->postJson(self::ORGANIZE, ['action' => 'group', 'event' => $this->event->ulid,
            'files' => [$first->ulid, $firstCopy->ulid], 'cover' => $first->ulid])->assertUnprocessable()
            ->assertJsonPath('message', 'These photos are already in one group. Select another photo or group to merge with it.');
        $this->applyEdit($this->owner, ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$first->ulid, $second->ulid], 'cover' => $second->ulid], 4);
        $this->assertCount(1, Media::whereKey([$first->id, $firstCopy->id, $second->id, $secondCopy->id])->pluck('curated_group_ulid')->unique());
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $second->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 4);
    }

    public function test_only_an_admin_merges_a_group_that_holds_another_uploaders_version(): void
    {
        $mine = $this->photo();
        $theirs = $this->photo(['user_id' => $this->viewer->id]);
        $other = $this->photo();
        DB::table('media')->whereIn('id', [$mine->id, $theirs->id])->update(['version_group_ulid' => $mine->ulid]);
        $body = ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$mine->ulid, $other->ulid], 'cover' => $other->ulid];
        $this->actingAs($this->owner)->postJson(self::ORGANIZE, $body)->assertConflict()
            ->assertJsonPath('message', "A selected group includes other people's versions. Ask an Event admin to merge it.");
        $this->assertNull($mine->fresh()->curated_group_ulid);
        $this->applyEdit(User::findOrFail(100), $body, 3);
        $this->assertSame($theirs->fresh()->curated_group_ulid, $other->fresh()->curated_group_ulid);
    }

    public function test_a_merge_leaves_versions_the_actor_cannot_see_where_they_are(): void
    {
        $one = $this->photo();
        $hidden = $this->photo(['photo_group_ulid' => $one->ulid]);
        $two = $this->photo();
        DB::table('media')->where('id', $hidden->id)->update(['moderation_status' => 'hidden']);
        $this->applyEdit($this->owner, ['action' => 'group', 'event' => $this->event->ulid, 'files' => [$one->ulid, $two->ulid], 'cover' => $one->ulid], 2);
        $this->assertNull($hidden->fresh()->curated_group_ulid);
    }

    public function test_a_folder_move_is_scoped_to_the_owner_and_rechecks_the_audience_and_versions(): void
    {
        $target = Event::create(['name' => 'Dinner', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $one = $this->photo(['source_path' => 'Reception/1.jpg']);
        $two = $this->photo(['source_path' => 'Reception/sub/2.jpg', 'photo_group_ulid' => $one->ulid]);
        $other = $this->photo(['source_path' => 'Reception/3.jpg', 'user_id' => $this->viewer->id]);
        $near = $this->photo(['source_path' => 'Reception2/4.jpg']);
        $body = ['action' => 'move', 'folder' => 'Reception', 'event' => $this->event->ulid, 'destination' => $target->ulid];
        $this->actingAs($this->owner)->postJson(self::ORGANIZE, $body)->assertNotFound();
        $target->members()->attach($this->owner);
        $token = $this->postJson(self::ORGANIZE, $body)->assertOk()->assertJsonPath('data.destination.visibility', 'specific')->json('data.confirmation');
        $target->members()->attach($this->viewer);
        $this->postJson(self::ORGANIZE, $body + ['confirmation' => $token])->assertConflict();
        $this->assertSame($this->event->id, $one->fresh()->event_id);
        DB::table('media')->where('id', $two->id)->update(['version_group_ulid' => $one->ulid, 'version_inherited' => true]);
        $this->applyEdit($this->owner, $body, 2);
        $this->assertSame($target->id, $one->fresh()->event_id);
        $this->assertSame($target->id, $two->fresh()->event_id);
        $this->assertSame($one->ulid, $two->fresh()->photo_group_ulid);
        $this->assertNull($two->fresh()->version_group_ulid);
        $this->assertSame($this->event->id, $other->fresh()->event_id);
        $this->assertSame($this->event->id, $near->fresh()->event_id);
        $this->assertSame($one->object_key, $one->fresh()->object_key);
    }

    public function test_delivery_sized_folder_move_preserves_all_894_pairs_and_14_singles(): void
    {
        $destination = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $base = Media::factory()->for($this->owner)->approved()->make([
            'event_id' => $this->event->id, 'purpose' => MediaPurpose::Event, 'discoverable' => false,
            'created_at' => now(), 'updated_at' => now(), 'submitted_at' => now(),
        ])->getAttributes();
        $rows = [];
        foreach (range(1, 908) as $number) {
            $folder = $number <= 302 ? 'Reception/' : 'Details/';
            foreach ($number <= 894 ? ['copy', ''] : [''] as $suffix) {
                $name = sprintf('%04d%s.jpg', $number, $suffix);
                $rows[] = [...$base, 'ulid' => (string) Str::ulid(), 'object_key' => 'delivery/'.$name, 'source_path' => $folder.$name, 'original_filename' => $name];
            }
        }
        foreach (array_chunk($rows, 30) as $chunk) {
            DB::table('media')->insert($chunk);
        }
        $this->artisan('events:repair-photo-versions', ['event' => $this->event->ulid, '--owner' => $this->owner->id,
            '--version-suffix' => 'copy', '--apply' => true])->expectsOutputToContain('894 pairs to group')->assertSuccessful();
        $this->applyEdit($this->owner, ['action' => 'move', 'event' => $this->event->ulid, 'destination' => $destination->ulid, 'folder' => 'Reception'], 604);
        $this->assertSame(604, $destination->media()->count());
        $this->assertSame(14, Media::whereNull('curated_group_ulid')->count());
        $this->assertSame(894, Media::whereNotNull('curated_group_ulid')->groupBy('event_id', 'curated_group_ulid')
            ->havingRaw('COUNT(*) = 2 AND SUM(version_cover) = 1')->get(['event_id', 'curated_group_ulid'])->count());
        $this->assertSame(0, Media::where('version_cover', true)->where('original_filename', 'like', '%copy.jpg')->count());
        $this->assertSame(302, app(EventPhotoVersions::class)->collapse($destination->media()->getQuery())->count());
    }

    public function test_repair_is_dry_by_default_idempotent_and_prefers_the_original_even_when_it_arrived_last(): void
    {
        $grey = RecolourMatchTest::scene();
        imagefilter($grey, IMG_FILTER_GRAYSCALE);
        $copy = $this->photo(['original_filename' => '0497copy.jpg', 'thumbnail_key' => $this->thumbnail($grey)]);
        $original = $this->photo(['original_filename' => '0497.jpg', 'thumbnail_key' => $this->thumbnail(RecolourMatchTest::scene())]);
        $args = ['event' => $this->event->ulid, '--owner' => $this->owner->id, '--version-suffix' => 'copy'];
        $this->artisan('events:repair-photo-versions', $args)->expectsOutputToContain('1 pairs to group')->assertSuccessful();
        $this->assertNull($original->fresh()->curated_group_ulid);
        $this->assertNull($copy->fresh()->photo_colour_score);
        $args['--apply'] = true;
        $this->artisan('events:repair-photo-versions', $args)->assertSuccessful();
        $this->assertGreaterThan($copy->fresh()->photo_colour_score, $original->fresh()->photo_colour_score);
        $this->artisan('events:repair-photo-versions', $args)->expectsOutputToContain('0 pairs to group, 1 already grouped')->assertSuccessful();
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $original->ulid);
    }

    public function test_colour_can_win_after_a_grey_root_but_an_inherited_variant_cannot_displace_another_uploaders_verified_photo(): void
    {
        $base = ['captured_at' => '2026-10-03 21:09:33'];
        $grey = RecolourMatchTest::scene();
        imagefilter($grey, IMG_FILTER_GRAYSCALE);
        $copy = $this->photo($base + ['perceptual_hash' => $this->farHash(1), 'thumbnail_key' => $this->thumbnail($grey)]);
        $colour = $this->photo($base + ['perceptual_hash' => $this->farHash(20), 'thumbnail_key' => $this->thumbnail(RecolourMatchTest::scene())]);
        app(PhotoVersionGroups::class)->processPending(10, $this->owner->id);
        $this->assertTrue((bool) $colour->fresh()->version_inherited);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $colour->ulid)
            ->assertJsonPath('data.0.photo_versions.preferred_ulid', $colour->ulid);
        $this->getJson('/api/events/media/'.$copy->ulid.'/variants')->assertOk()->assertJsonPath('preferred_ulid', $colour->ulid);
        $other = $this->photo(['user_id' => $this->viewer->id]);
        DB::table('media')->where('id', $other->id)->update(['version_group_ulid' => $copy->ulid, 'version_sha256' => str_repeat('a', 64), 'version_width' => 1200, 'version_height' => 1200]);
        $this->getJson('/api/events/media')->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $other->ulid);
        $this->getJson('/api/events/media?attendee_id='.$this->owner->id)->assertJsonPath('data.0.ulid', $colour->ulid);
    }

    public function test_worker_checks_submitted_recolours_outside_submit_and_scores_them(): void
    {
        $base = ['captured_at' => '2026-10-03 21:09:33'];
        $colour = $this->photo($base + ['perceptual_hash' => $this->farHash(20), 'thumbnail_key' => $this->thumbnail(RecolourMatchTest::scene())]);
        $grey = RecolourMatchTest::scene();
        imagefilter($grey, IMG_FILTER_GRAYSCALE);
        $copy = $this->photo($base + ['perceptual_hash' => $this->farHash(1), 'thumbnail_key' => $this->thumbnail($grey)]);
        app(EventPhotoVersions::class)->groupSubmittedPhotos([$colour, $copy]);
        $this->assertNull($copy->fresh()->photo_group_ulid);
        app(PhotoVersionGroups::class)->processPending(10, $this->owner->id);
        $this->assertSame($colour->ulid, $copy->fresh()->photo_group_ulid);
        $this->assertGreaterThan($copy->fresh()->photo_colour_score, $colour->fresh()->photo_colour_score);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $colour->ulid);
    }

    private User $owner;

    private User $viewer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true, 'instance.modules.favorites' => true]);
        User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create(['library_enabled' => true]);
        $this->viewer = User::factory()->approved()->create(['library_enabled' => true]);
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        Notification::fake();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/photo');
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => ['Content-Type' => 'image/jpeg']]);
        });
    }

    private function hash(int $first = 0): string
    {
        return base64_encode(chr($first).str_repeat("\0", 31));
    }

    private function photo(array $attributes = [], array $metadata = []): Media
    {
        $media = Media::factory()->for($this->owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id,
            'discoverable' => false, 'announce_on_approval' => false,
            'perceptual_hash' => $this->hash(), 'size_bytes' => 8,
            ...$attributes,
        ]);
        $media->forceFill(EventPhotoVersions::metadataAttributes($metadata === [] ? ['width' => 1000, 'height' => 1000] : $metadata));
        $media->reviewed_object_key = 'reviewed/'.$media->ulid;
        $media->save();
        Storage::disk($media->disk)->put($media->object_key, 'original');
        Storage::disk($media->disk)->put($media->reviewed_object_key, 'reviewed');

        return $media;
    }

    private function group(Media $media): void
    {
        DB::transaction(function () use ($media): void {
            User::whereKey($media->user_id)->lockForUpdate()->firstOrFail();
            Event::whereKey($media->event_id)->lockForUpdate()->firstOrFail();
            Media::whereKey($media->id)->lockForUpdate()->firstOrFail();
            app(EventPhotoVersions::class)->groupCompletedPhoto($media->refresh());
        });
    }

    public function test_comparison_requires_the_original_and_has_a_per_upload_budget(): void
    {
        $time = '2026-10-03 21:09:33';
        $this->photo(['captured_at' => $time, 'perceptual_hash' => $this->farHash(20), 'thumbnail_key' => $this->thumbnail(RecolourMatchTest::scene())]);
        $target = $this->photo(['captured_at' => $time, 'perceptual_hash' => $this->farHash(1),
            'thumbnail_key' => $this->thumbnail(RecolourMatchTest::scene()), 'upload_status' => 'pending']);
        Storage::disk($target->disk)->delete($target->object_key);
        $versions = app(EventPhotoVersions::class);
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('readStream')->twice()->andReturnUsing(
                fn (string $disk, string $key) => Storage::disk($disk)->readStream($key));
        });
        $this->assertNull($versions->recolouredCandidateId($target));
        Storage::disk($target->disk)->put($target->object_key, 'original');
        $this->assertNotNull($versions->recolouredCandidateId($target));
        $this->assertNull($versions->recolouredCandidateId($target));
    }

    public function test_a_recolour_shot_the_same_second_joins_its_photo_though_its_hash_is_far(): void
    {
        // Thumbnails are read before completion takes its locks, never under them.
        $outerLevel = DB::transactionLevel();
        $readLevels = [];
        $this->partialMock(FileStorageService::class, function ($mock) use (&$readLevels): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/photo');
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => ['Content-Type' => 'image/jpeg']]);
            $mock->shouldReceive('readStream')->andReturnUsing(function (string $disk, string $key) use (&$readLevels) {
                $readLevels[] = DB::transactionLevel();

                return Storage::disk($disk)->readStream($key);
            });
        });
        $colour = $this->photo(['captured_at' => '2026-10-03 21:09:33', 'perceptual_hash' => $this->farHash(20), 'thumbnail_key' => $this->thumbnail(RecolourMatchTest::scene())]);
        $grey = RecolourMatchTest::scene();
        imagefilter($grey, IMG_FILTER_GRAYSCALE);
        // Every hash here is at least 32 bits from every other: no near match.
        $copy = $this->upload('2026-10-03T21:09:33+00:00', $grey, $this->farHash(1));
        $this->assertSame($colour->ulid, $copy->photo_group_ulid);
        $this->assertNull($colour->fresh()->photo_group_ulid);
        $this->assertNotEmpty($readLevels);
        $this->assertSame([$outerLevel], array_values(array_unique($readLevels)));

        // Uploaded the other way round, the colour photo joins the copy. A
        // configured limit of 0 means no thumbnail size limit, not "read nothing".
        $laterGrey = RecolourMatchTest::scene(shift: 5);
        imagefilter($laterGrey, IMG_FILTER_GRAYSCALE);
        $firstCopy = $this->photo(['captured_at' => '2026-10-03 21:10:00', 'perceptual_hash' => $this->farHash(2), 'thumbnail_key' => $this->thumbnail($laterGrey)]);
        $laterColour = $this->upload('2026-10-03T21:10:00+00:00', RecolourMatchTest::scene(shift: 5), $this->farHash(3), beforeCompletion: fn () => config(['media.thumbnail.max_bytes' => 0]));
        $this->assertSame($firstCopy->ulid, $laterColour->photo_group_ulid);
    }

    public function test_a_burst_neighbour_another_second_or_a_missing_thumbnail_stays_apart(): void
    {
        $this->photo(['captured_at' => '2026-10-03 21:09:33', 'perceptual_hash' => $this->farHash(20), 'thumbnail_key' => $this->thumbnail(RecolourMatchTest::scene())]);
        $this->photo(['captured_at' => '2026-10-03 21:12:00', 'perceptual_hash' => $this->farHash(21), 'thumbnail_key' => 'thumbnails/missing.jpg']);
        $grey = RecolourMatchTest::scene();
        imagefilter($grey, IMG_FILTER_GRAYSCALE);

        $apart = [
            $this->upload('2026-10-03T21:09:33+00:00', RecolourMatchTest::scene(shift: 40), $this->farHash(4)),
            $this->upload('2026-10-03T21:09:34+00:00', $grey, $this->farHash(5)),
            $this->upload('2026-10-03T21:09:33+00:00', $grey, $this->farHash(6), ['width' => 1000, 'height' => 667]),
            $this->upload('2026-10-03T21:12:00+00:00', $grey, $this->farHash(7)),
        ];
        foreach ($apart as $photo) {
            $this->assertNull($photo->photo_group_ulid);
        }
    }

    /**
     * Upload and complete a photo through the Event API, with a thumbnail.
     *
     * @param  array{width: int, height: int}  $size
     */
    private function upload(string $capturedAt, \GdImage $thumbnail, string $hash, array $size = ['width' => 1000, 'height' => 1000], ?\Closure $beforeCompletion = null): Media
    {
        $bytes = RecolourMatchTest::jpeg($thumbnail);
        $ulid = $this->actingAs($this->owner)->postJson('/api/events/'.$this->event->ulid.'/uploads', [
            'type' => 'photo', 'filename' => uniqid().'.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'perceptual_hash' => $hash, 'photo_metadata' => $size, 'captured_at' => $capturedAt,
            'has_thumbnail' => true, 'thumbnail_size' => strlen($bytes),
        ])->assertCreated()->json('data.ulid');
        $media = Media::query()->where('ulid', $ulid)->firstOrFail();
        Storage::disk($media->disk)->put($media->object_key, 'original');
        Storage::disk((string) config('media.thumbnail_disk'))->put((string) $media->thumbnail_key, $bytes);
        if ($beforeCompletion !== null) {
            $beforeCompletion();
        }
        $this->postJson('/api/media/'.$media->id.'/complete')->assertOk();

        return $media->fresh();
    }

    /** Every byte $n: distinct values differ in at least 32 bits. */
    private function farHash(int $n): string
    {
        return base64_encode(str_repeat(chr($n), 32));
    }

    private function thumbnail(\GdImage $image): string
    {
        $key = 'thumbnails/'.uniqid().'.jpg';
        Storage::disk((string) config('media.thumbnail_disk'))->put($key, RecolourMatchTest::jpeg($image));

        return $key;
    }

    public function test_cross_format_near_hashes_group_without_changing_any_original_or_root_row(): void
    {
        $heic = $this->photo(['mime_type' => 'image/heic', 'original_filename' => 'original.HEIC']);
        $jpeg = $this->photo(['mime_type' => 'image/jpeg', 'perceptual_hash' => $this->hash(1)]);
        $png = $this->photo(['mime_type' => 'image/png', 'perceptual_hash' => $this->hash(3)]);
        $this->group($jpeg);
        $this->group($png);
        $this->assertNull($heic->fresh()->photo_group_ulid);
        $this->assertSame($heic->ulid, $jpeg->fresh()->photo_group_ulid);
        $this->assertSame($heic->ulid, $png->fresh()->photo_group_ulid);
        $this->assertSame(3, Media::count());
        foreach ([$heic, $jpeg, $png] as $media) {
            $this->assertSame('original', Storage::disk('photos')->get($media->object_key));
            $this->assertSame('reviewed', Storage::disk('photos')->get($media->reviewed_object_key));
        }
    }

    public function test_indexed_exact_hash_can_find_an_original_older_than_the_recent_near_match_window(): void
    {
        $old = $this->photo();
        Media::factory()->for($this->owner)->approved()->count(EventPhotoVersions::NEAR_CANDIDATE_LIMIT + 1)->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id,
            'perceptual_hash' => base64_encode(str_repeat("\xff", 32)),
        ]);
        $latest = $this->photo();
        $this->group($latest);
        $this->assertSame($old->ulid, $latest->fresh()->photo_group_ulid);
    }

    public function test_base64_hashes_are_case_sensitive_even_on_a_case_insensitive_database(): void
    {
        $this->photo();
        $different = $this->photo(['perceptual_hash' => strtolower($this->hash())]);
        $this->group($different);
        $this->assertNull($different->fresh()->photo_group_ulid);
    }

    public function test_preferred_version_ranks_resolution_then_metadata_including_location_not_format_or_file_size(): void
    {
        $heic = $this->photo(['mime_type' => 'image/heic', 'size_bytes' => 9000000], ['width' => 4000, 'height' => 3000]);
        $jpeg = $this->photo(['mime_type' => 'image/jpeg', 'photo_group_ulid' => $heic->ulid, 'size_bytes' => 20000000], ['width' => 2000, 'height' => 1500, 'has_gps' => true, 'has_camera' => true]);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $heic->ulid);
        $png = $this->photo(['mime_type' => 'image/png', 'photo_group_ulid' => $heic->ulid, 'size_bytes' => 100], ['width' => 4000, 'height' => 3000, 'has_gps' => true, 'has_capture_time' => true, 'has_camera' => true]);
        $this->getJson('/api/events/media')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.ulid', $png->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 3)
            ->assertJsonPath('data.0.photo_versions.preferred_ulid', $png->ulid)->assertJsonPath('data.0.photo_details.has_gps', true)
            ->assertJsonPath('data.0.photo_details.width', 4000);
        $variants = $this->getJson('/api/events/media/'.$jpeg->ulid.'/variants')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('preferred_ulid', $png->ulid)->assertJsonPath('data.0.ulid', $png->ulid);
        $this->assertSame([$png->ulid, $heic->ulid, $jpeg->ulid], array_column($variants->json('data'), 'ulid'));
    }

    public function test_hidden_pending_rejected_blocked_and_other_event_variants_do_not_influence_counts_or_preference(): void
    {
        $root = $this->photo();
        $small = $this->photo(['photo_group_ulid' => $root->ulid], ['width' => 500, 'height' => 500]);
        foreach (['pending', 'rejected'] as $status) {
            $this->photo(['photo_group_ulid' => $root->ulid, 'moderation_status' => $status], ['width' => 9000, 'height' => 9000, 'has_gps' => true]);
        }
        $blocked = User::factory()->approved()->create();
        Block::create(['blocker_id' => $blocked->id, 'blocked_user_id' => $this->viewer->id]);
        $this->photo(['user_id' => $blocked->id, 'photo_group_ulid' => $root->ulid], ['width' => 9000, 'height' => 9000]);
        $unapproved = User::factory()->pendingApproval()->create();
        $this->photo(['user_id' => $unapproved->id, 'photo_group_ulid' => $root->ulid], ['width' => 9000, 'height' => 9000]);
        $other = Event::create(['name' => 'Private shower', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $secret = $this->photo(['event_id' => $other->id, 'photo_group_ulid' => $root->ulid], ['width' => 9000, 'height' => 9000]);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $root->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 2);
        $this->getJson('/api/events/media/'.$small->ulid.'/variants')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('preferred_ulid', $root->ulid)->assertJsonMissing(['ulid' => $secret->ulid]);
        $this->getJson('/api/events/media/'.$secret->ulid.'/variants')->assertNotFound();
    }

    public function test_owner_private_pending_root_is_not_collapsed_with_an_approved_variant_or_used_for_preference(): void
    {
        $root = $this->photo(['moderation_status' => 'pending'], ['width' => 9000, 'height' => 9000]);
        $approved = $this->photo(['photo_group_ulid' => $root->ulid]);
        $this->actingAs($this->owner)->getJson('/api/events/media')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/events/media/'.$root->ulid.'/variants')->assertNotFound();
        $this->getJson('/api/events/media/'.$approved->ulid.'/variants')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('preferred_ulid', $approved->ulid)->assertJsonPath('data.0.photo_versions', null);
    }

    public function test_matching_hints_and_legacy_groups_never_merge_different_uploaders(): void
    {
        $root = $this->photo();
        $other = $this->photo(['user_id' => User::factory()->approved()->create()->id], ['width' => 2000, 'height' => 2000]);
        $this->group($other);
        $this->assertNull($other->refresh()->photo_group_ulid);
        $other->forceFill(['photo_group_ulid' => $root->ulid])->save();
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.photo_versions', null)->assertJsonPath('data.1.photo_versions', null);
        foreach ([$root, $other] as $photo) {
            $this->getJson('/api/events/media/'.$photo->ulid.'/variants')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('preferred_ulid', $photo->ulid);
        }
        $this->getJson('/api/events/media?attendee_id='.$this->owner->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $root->ulid);
    }

    public function test_collapsing_happens_after_concrete_favorite_and_attendee_filters(): void
    {
        $root = $this->photo();
        $preferred = $this->photo(['photo_group_ulid' => $root->ulid], ['width' => 2000, 'height' => 2000]);
        Favorite::create(['user_id' => $this->viewer->id, 'favoritable_id' => $root->id, 'favoritable_type' => (new Media)->getMorphClass()]);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonPath('data.0.ulid', $preferred->ulid);
        $this->getJson('/api/events/media?favorites_of='.$this->viewer->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $root->ulid)->assertJsonPath('data.0.favorited', true)
            ->assertJsonPath('data.0.photo_versions.is_preferred', false);
        $this->getJson('/api/events/media?attendee_id='.$this->owner->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $preferred->ulid);
    }

    public function test_grouped_pagination_has_stable_unique_cards_without_loading_all_variants(): void
    {
        $preferred = [];
        for ($i = 0; $i < 25; $i++) {
            $root = $this->photo(['created_at' => now()->subMinutes($i)]);
            $preferred[] = $this->photo(['photo_group_ulid' => $root->ulid, 'created_at' => $root->created_at], ['width' => 2000, 'height' => 2000])->ulid;
        }
        // Without capture times, time-taken order falls back to upload time: oldest first.
        foreach (['' => array_reverse($preferred), 'sort=recent&' => $preferred] as $sort => $expected) {
            $first = $this->actingAs($this->viewer)->getJson('/api/events/media?'.$sort.'page=1')->assertOk()->assertJsonCount(24, 'data')->assertJsonPath('meta.total', 25);
            $last = $this->getJson('/api/events/media?'.$sort.'page=2')->assertOk()->assertJsonCount(1, 'data');
            $actual = [...array_column($first->json('data'), 'ulid'), ...array_column($last->json('data'), 'ulid')];
            $this->assertSame($expected, $actual);
            $again = $this->getJson('/api/events/media?'.$sort.'page=1')->assertOk();
            $this->assertSame(array_column($first->json('data'), 'ulid'), array_column($again->json('data'), 'ulid'));
        }
    }

    public function test_revocation_hides_versions_but_keeps_a_saved_concrete_original_and_its_metadata(): void
    {
        $this->event->update(['visibility' => 'specific']);
        $this->event->members()->attach([$this->owner->id, $this->viewer->id]);
        $root = $this->photo([], ['width' => 1000, 'height' => 1000, 'has_gps' => true]);
        $this->photo(['photo_group_ulid' => $root->ulid], ['width' => 2000, 'height' => 2000]);
        $saved = app(LibraryService::class)->saveMedia($this->viewer, $root->ulid, null);
        $this->event->members()->detach($this->viewer);
        $this->actingAs($this->viewer)->getJson('/api/events/media/'.$root->ulid.'/variants')->assertNotFound();
        $this->getJson('/api/events/media')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/library/items/'.$saved->ulid)->assertOk()->assertJsonPath('data.available', true);
        $this->assertSame($root->id, $saved->fresh()->media_id);
        $this->assertTrue($root->fresh()->photo_metadata['has_gps']);
        $this->assertSame('original', Storage::disk('photos')->get($root->object_key));
    }

    public function test_non_event_and_other_event_media_never_match_even_identical_hashes(): void
    {
        $root = $this->photo();
        foreach ([MediaPurpose::Gallery, MediaPurpose::Library] as $purpose) {
            $private = $this->photo(['purpose' => $purpose, 'event_id' => null]);
            app(EventPhotoVersions::class)->groupCompletedPhoto($private);
            $this->assertNull($private->fresh()->photo_group_ulid);
        }
        $event = Event::create(['name' => 'Another event', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $other = $this->photo(['event_id' => $event->id]);
        $this->group($other);
        $this->assertNull($other->fresh()->photo_group_ulid);
        $this->assertNull($root->fresh()->photo_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media?event_ulid='.$this->event->ulid)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_upload_metadata_is_bounded_flags_only_and_resolution_cannot_be_forged_through_rank_fields(): void
    {
        $payload = ['type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8, 'title' => null,
            'perceptual_hash' => $this->hash(), 'photo_metadata' => ['width' => 4000, 'height' => 3000, 'has_gps' => true, 'has_capture_time' => true, 'has_camera' => true],
            'photo_pixel_area' => 999999999999, 'photo_group_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'];
        $this->actingAs($this->owner)->postJson('/api/events/'.$this->event->ulid.'/uploads', $payload)->assertCreated();
        $photo = Media::firstOrFail();
        $this->assertSame(12000000, $photo->photo_pixel_area);
        $this->assertSame(7, $photo->photo_metadata_score);
        $this->assertNull($photo->photo_group_ulid);
        $this->assertSame(['has_gps' => true, 'has_capture_time' => true, 'has_camera' => true], $photo->photo_metadata);
        foreach ([['width' => 100001, 'height' => 3000], ['width' => 4000], ['latitude' => 45.1], ['has_camera' => 'private camera name']] as $invalid) {
            $this->postJson('/api/events/'.$this->event->ulid.'/uploads', [...$payload, 'photo_metadata' => $invalid])->assertUnprocessable();
        }
        $this->assertSame(1, Media::count());
    }

    public function test_completion_groups_the_new_original_but_keeps_it_separate_until_reviewed(): void
    {
        $root = $this->photo();
        $this->actingAs($this->owner)->postJson('/api/events/'.$this->event->ulid.'/uploads', [
            'type' => 'photo', 'filename' => 'copy.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'perceptual_hash' => $this->hash(), 'photo_metadata' => ['width' => 4000, 'height' => 3000, 'has_gps' => true],
        ])->assertCreated();
        $copy = Media::whereKeyNot($root->id)->firstOrFail();
        Storage::disk('photos')->put($copy->object_key, 'original');
        $this->postJson('/api/media/'.$copy->id.'/complete')->assertOk();
        $this->assertSame($root->ulid, $copy->fresh()->photo_group_ulid);
        $this->getJson('/api/events/media')->assertOk()->assertJsonCount(2, 'data');
        app(MediaModerationService::class)->approve($copy->refresh(), User::findOrFail(100));
        $this->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $copy->ulid);
        $this->assertSame('original', Storage::disk('photos')->get($root->object_key));
        $this->assertSame('original', Storage::disk('photos')->get($copy->object_key));
    }

    public function test_animated_or_out_of_scope_formats_are_not_grouped_or_collapsed_as_still_photos(): void
    {
        $root = $this->photo();
        foreach (['image/gif', 'image/avif'] as $mime) {
            $photo = $this->photo(['mime_type' => $mime]);
            $this->group($photo);
            $this->assertNull($photo->fresh()->photo_group_ulid);
            // Even a stale legacy group marker must not collapse animation.
            $photo->forceFill(['photo_group_ulid' => $root->ulid])->saveQuietly();
        }
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_media_restriction_and_module_gate_apply_to_variants_and_visible_group_counts(): void
    {
        $root = $this->photo();
        $mine = $this->photo(['user_id' => $this->viewer->id, 'photo_group_ulid' => $root->ulid], ['width' => 500, 'height' => 500]);
        UserRestriction::factory()->for($this->viewer)->capability(RestrictionCapability::MediaView)->create();
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $mine->ulid)->assertJsonPath('data.0.photo_versions', null);
        $this->getJson('/api/events/media/'.$root->ulid.'/variants')->assertNotFound();
        $this->getJson('/api/events/media/'.$mine->ulid.'/variants')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('preferred_ulid', $mine->ulid)->assertJsonPath('data.0.photo_versions', null);
        config(['instance.modules.events' => false]);
        $this->getJson('/api/events/media/'.$mine->ulid.'/variants')->assertNotFound();
    }

    public function test_search_matches_only_visible_gallery_cards_after_version_collapse(): void
    {
        $root = $this->photo(['title' => 'Été 100%_fun', 'captured_at' => '2026-06-10 12:00:00']);
        $this->photo(['title' => 'Shadow copy', 'photo_group_ulid' => $root->ulid, 'captured_at' => '2026-06-01 12:00:00'],
            ['width' => 500, 'height' => 500]);
        $this->photo(['title' => 'Été 1001fun', 'captured_at' => '2026-06-12 00:00:00']);
        $this->photo(['title' => 'Shadow pending', 'moderation_status' => 'pending']);
        $this->photo(['title' => 'Shadow private', 'audience' => 'specific']);
        $blocked = User::factory()->approved()->create();
        Block::create(['blocker_id' => $blocked->id, 'blocked_user_id' => $this->viewer->id]);
        $this->photo(['title' => 'Shadow blocked', 'user_id' => $blocked->id]);
        $other = Event::create(['name' => 'Private', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $this->photo(['title' => 'Shadow hidden', 'event_id' => $other->id]);

        $url = '/api/events/media?event_ulid='.$this->event->ulid;
        $this->actingAs($this->viewer)->getJson($url.'&title='.urlencode('été 100%_').'&from=2026-06-10&to=2026-06-10')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $root->ulid)
            ->assertJsonPath('data.0.photo_versions.visible_count', 2);
        $this->getJson($url.'&title='.urlencode('été 100%_'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url.'&title=shadow')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($url.'&from=2026-06-01&to=2026-06-01')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/events/media?event_ulid='.$other->ulid.'&title=shadow')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'&title=shadow&review=1')->assertForbidden();
    }
}
