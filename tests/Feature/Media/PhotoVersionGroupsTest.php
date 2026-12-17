<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Block;
use App\Models\Character;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventPhotoVersions;
use App\Services\FileStorageService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Versions of one photo from different uploaders share a card in Event
 * galleries and Explore, computed only from what the viewer can see
 * (docs/event-photo-versions.md).
 */
class PhotoVersionGroupsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $alice;

    private User $bob;

    private User $viewer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        $this->admin = User::factory()->admin()->create(['id' => 100]);
        $this->alice = User::factory()->approved()->create(['display_name' => 'Alice']);
        $this->bob = User::factory()->approved()->create(['display_name' => 'Bob Private', 'name' => 'Bob Real Name']);
        $this->viewer = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/photo');
            $mock->shouldReceive('providesDirectUrls')->andReturn(false);
        });
    }

    /** A hash whose first byte is $first: hash(1) is one bit from hash(0). */
    private function hash(int $first = 0): string
    {
        return base64_encode(chr($first).str_repeat("\0", 31));
    }

    /** Distinct values differ in at least 32 bits. */
    private function farHash(int $n): string
    {
        return base64_encode(str_repeat(chr($n), 32));
    }

    /** @param array{width: int, height: int} $size */
    private function eventPhoto(User $owner, array $attributes = [], array $size = ['width' => 1000, 'height' => 1000]): Media
    {
        return Media::factory()->for($owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id,
            'discoverable' => false, 'announce_on_approval' => false, 'size_bytes' => 8,
            ...$this->verified($attributes + ['perceptual_hash' => $this->hash()], $size),
            'perceptual_hash' => $this->hash(), ...EventPhotoVersions::metadataAttributes($size), ...$attributes,
        ]);
    }

    /** @param array{width: int, height: int}|null $size */
    private function galleryPhoto(User $owner, array $attributes = [], ?array $size = ['width' => 1000, 'height' => 1000]): Media
    {
        return Media::factory()->for($owner)->approved()->create([
            ...$this->verified($attributes, $size),
            ...($size === null ? [] : EventPhotoVersions::metadataAttributes($size)), ...$attributes,
        ]);
    }

    /** Simulate the trusted reader independently of the uploaded metadata. */
    private function verified(array $attributes, ?array $size): array
    {
        return [
            'version_sha256' => hash('sha256', $attributes['file_hash'] ?? fake()->uuid()),
            'version_hash' => $attributes['perceptual_hash'] ?? null,
            'version_width' => $size['width'] ?? null, 'version_height' => $size['height'] ?? null,
        ];
    }

    public function test_browser_claims_do_not_group_or_rank_and_changed_review_keys_invalidate_the_measurement(): void
    {
        $image = imagecreatetruecolor(60, 40);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        $storage = app(FileStorageService::class);
        $storage->shouldReceive('readStream')->twice()->andReturnUsing(function () use ($bytes) {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);

            return $stream;
        });
        $hints = ['file_hash' => 'same', 'perceptual_hash' => $this->hash(), 'size_bytes' => strlen($bytes)];
        $first = Media::factory()->for($this->alice)->approved()->create($hints + ['reviewed_object_key' => 'reviewed/a']);
        $copy = Media::factory()->for($this->bob)->approved()->create($hints + ['reviewed_object_key' => 'reviewed/b', 'photo_pixel_area' => 999999999]);
        $other = Media::factory()->approved()->create($hints);
        $this->assertNull($copy->fresh()->version_group_ulid);
        $this->artisan('media:group-photo-versions')->expectsOutput('Grouped 2 photo(s).')->assertSuccessful();
        $this->assertNull($other->fresh()->version_group_ulid);
        $this->assertSame(hash('sha256', $bytes), $copy->refresh()->version_sha256);
        $this->assertSame(60, $copy->version_width);
        $this->assertSame($first->ulid, $copy->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/explore')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonMissing(['id' => $copy->id]);
        $copy->forceFill(['reviewed_object_key' => 'reviewed/replacement'])->save();
        $this->assertNull($copy->refresh()->version_sha256);
        $this->assertNull($copy->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/explore')->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function test_conflicting_server_hashes_override_identical_browser_claims(): void
    {
        $claims = ['file_hash' => 'claimed', 'perceptual_hash' => $this->hash()];
        $this->eventPhoto($this->alice, $claims);
        $other = $this->eventPhoto($this->bob, $claims + ['version_sha256' => hash('sha256', 'different'), 'version_hash' => $this->farHash(7)]);
        $this->assertSame($other->ulid, $other->fresh()->version_group_ulid);
    }

    public function test_event_photos_from_different_attendees_share_one_card_showing_the_best_copy(): void
    {
        $original = $this->eventPhoto($this->alice, ['file_hash' => 'airdrop']);
        $copy = $this->eventPhoto($this->bob, ['file_hash' => 'airdrop', 'perceptual_hash' => $this->farHash(7)], ['width' => 2000, 'height' => 2000]);

        $this->assertSame($original->ulid, $copy->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $copy->ulid)
            ->assertJsonPath('data.0.photo_versions.visible_count', 2)
            ->assertJsonPath('data.0.photo_versions.preferred_ulid', $copy->ulid)
            ->assertJsonMissingPath('data.0.version_group_ulid');
        $variants = $this->getJson('/api/events/media/'.$original->ulid.'/variants')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('preferred_ulid', $copy->ulid);
        $this->assertSame(['Bob Private', 'Alice'], array_column(array_column($variants->json('data'), 'uploader'), 'display_name'));
        $this->getJson('/api/events/media/'.$copy->ulid)->assertOk()->assertJsonPath('data.photo_versions.visible_count', 2);
    }

    public function test_near_event_hashes_group_only_at_the_same_aspect_ratio(): void
    {
        $original = $this->eventPhoto($this->alice);
        $near = $this->eventPhoto($this->bob, ['perceptual_hash' => $this->hash(1)], ['width' => 3000, 'height' => 3000]);
        $cropped = $this->eventPhoto(User::factory()->approved()->create(), ['perceptual_hash' => $this->hash(1)], ['width' => 1000, 'height' => 750]);
        $different = $this->eventPhoto(User::factory()->approved()->create(), ['perceptual_hash' => $this->farHash(9)]);

        $this->assertSame($original->ulid, $near->fresh()->version_group_ulid);
        $this->assertSame($cropped->ulid, $cropped->fresh()->version_group_ulid);
        $this->assertSame($different->ulid, $different->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonFragment(['ulid' => $near->ulid])->assertJsonMissing(['ulid' => $original->ulid]);
    }

    public function test_an_uploaders_own_versions_join_another_attendees_copy_together(): void
    {
        $colour = $this->eventPhoto($this->alice, ['file_hash' => 'colour']);
        $grey = $this->eventPhoto($this->alice, ['photo_group_ulid' => $colour->ulid, 'perceptual_hash' => $this->farHash(2)]);
        $copy = $this->eventPhoto($this->bob, ['file_hash' => 'colour', 'perceptual_hash' => $this->farHash(3)], ['width' => 500, 'height' => 500]);

        $this->assertSame($colour->ulid, $grey->fresh()->version_group_ulid);
        $this->assertSame($colour->ulid, $copy->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.photo_versions.visible_count', 3);
    }

    public function test_a_photo_approved_before_joining_its_uploaders_versions_follows_them(): void
    {
        $colour = $this->eventPhoto($this->alice, ['file_hash' => 'colour']);
        $copy = $this->eventPhoto($this->bob, ['file_hash' => 'colour', 'perceptual_hash' => $this->farHash(3)]);
        // Approved without a match (an exempt upload is approved before completion groups it).
        $grey = $this->eventPhoto($this->alice, ['perceptual_hash' => $this->hash(1)], ['width' => 1000, 'height' => 750]);
        $this->assertSame($grey->ulid, $grey->fresh()->version_group_ulid);

        app(EventPhotoVersions::class)->groupCompletedPhoto($grey->refresh());
        $this->assertSame($colour->ulid, $grey->fresh()->photo_group_ulid);
        $this->assertSame($colour->ulid, $grey->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.photo_versions.visible_count', 3)->assertJsonFragment(['ulid' => $colour->ulid]);
        $this->assertSame($colour->ulid, $copy->fresh()->version_group_ulid);
    }

    public function test_an_unreviewed_event_copy_is_compared_only_once_approved(): void
    {
        $original = $this->eventPhoto($this->alice, ['file_hash' => 'same']);
        $pending = $this->eventPhoto($this->bob, ['file_hash' => 'same', 'moderation_status' => ModerationStatus::Pending], ['width' => 9000, 'height' => 9000]);

        $this->assertNull($pending->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $original->ulid)->assertJsonPath('data.0.photo_versions', null);

        $pending->refresh()->approve($this->admin);
        $this->assertSame($original->ulid, $pending->fresh()->version_group_ulid);
        $this->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $pending->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 2);
    }

    public function test_a_version_the_viewer_cannot_see_never_changes_their_event_card(): void
    {
        $original = $this->eventPhoto($this->alice, ['file_hash' => 'same']);
        $better = $this->eventPhoto($this->bob, ['file_hash' => 'same'], ['width' => 4000, 'height' => 4000]);
        $this->assertSame($original->ulid, $better->fresh()->version_group_ulid);
        Block::create(['blocker_id' => $this->bob->id, 'blocked_user_id' => $this->viewer->id]);

        // An attendee who sees only one version gets that version, alone.
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $original->ulid)->assertJsonPath('data.0.photo_versions', null);
        $this->getJson('/api/events/media/'.$original->ulid.'/variants')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('preferred_ulid', $original->ulid)->assertJsonMissing(['ulid' => $better->ulid]);
        $this->getJson('/api/events/media/'.$original->ulid)->assertOk()->assertJsonPath('data.photo_versions', null);

        // Another attendee sees both.
        $this->actingAs(User::factory()->approved()->create())->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $better->ulid)->assertJsonPath('data.0.photo_versions.visible_count', 2);
    }

    public function test_an_attendee_never_sees_versions_from_another_event(): void
    {
        $original = $this->eventPhoto($this->alice, ['file_hash' => 'same']);
        $shower = Event::create(['name' => 'Private shower', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $shower->members()->attach([$this->bob->id]);
        $secret = $this->eventPhoto($this->bob, ['file_hash' => 'same', 'event_id' => $shower->id], ['width' => 9000, 'height' => 9000]);

        $this->assertSame($secret->ulid, $secret->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $original->ulid)->assertJsonPath('data.0.photo_versions', null);
        $this->getJson('/api/events/media/'.$secret->ulid.'/variants')->assertNotFound();
        $this->actingAs($this->bob)->getJson('/api/events/media')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_explore_shows_one_card_with_the_best_copy_of_identical_photos(): void
    {
        $original = $this->galleryPhoto($this->alice, ['file_hash' => 'meme'], null);
        $copy = $this->galleryPhoto($this->bob, ['file_hash' => 'meme'], ['width' => 3000, 'height' => 2000]);

        $this->assertSame($original->ulid, $copy->fresh()->version_group_ulid);
        $item = $this->actingAs($this->viewer)->getJson('/api/explore')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $copy->id)
            ->assertJsonPath('data.0.versions.count', 2)->json('data.0');
        $this->assertArrayNotHasKey('uploaders', $item['versions']);
        $this->assertArrayNotHasKey('version_group_ulid', $item);
    }

    public function test_explore_never_compares_private_unlisted_or_unreviewed_copies(): void
    {
        $public = $this->galleryPhoto($this->alice, ['file_hash' => 'same']);
        $private = $this->galleryPhoto($this->bob, ['file_hash' => 'same', 'audience' => Audience::SpecificPeople]);
        $unlisted = $this->galleryPhoto($this->bob, ['file_hash' => 'same', 'discoverable' => false]);
        $pending = $this->galleryPhoto(User::factory()->approved()->create(), ['file_hash' => 'same', 'moderation_status' => ModerationStatus::Pending]);
        $library = $this->galleryPhoto(User::factory()->approved()->create(), ['file_hash' => 'same', 'purpose' => MediaPurpose::Library]);

        foreach ([$private, $unlisted, $pending, $library] as $copy) {
            $this->assertNull($copy->fresh()->version_group_ulid);
        }
        $this->actingAs($this->viewer)->getJson('/api/explore')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $public->id)->assertJsonMissingPath('data.0.versions');

        // Listed later, it is compared then.
        $unlisted->refresh()->forceFill(['discoverable' => true])->save();
        $this->assertSame($public->ulid, $unlisted->fresh()->version_group_ulid);
        $this->getJson('/api/explore')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.versions.count', 2);
    }

    public function test_a_version_the_viewer_cannot_see_never_changes_their_explore_card(): void
    {
        $original = $this->galleryPhoto($this->alice, ['file_hash' => 'same']);
        $better = $this->galleryPhoto($this->bob, ['file_hash' => 'same'], ['width' => 4000, 'height' => 4000]);
        Block::create(['blocker_id' => $this->bob->id, 'blocked_user_id' => $this->viewer->id]);

        $this->actingAs($this->viewer)->getJson('/api/explore')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $original->id)->assertJsonMissingPath('data.0.versions');
        // The uploader hiding their own media sees only the other copy, alone.
        $this->bob->forceFill(['explore_include_own' => false])->save();
        $this->actingAs($this->bob)->getJson('/api/explore')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $original->id)->assertJsonMissingPath('data.0.versions');
        // Made private later, it leaves everyone's card.
        $this->actingAs(User::factory()->approved()->create())->getJson('/api/explore')->assertOk()
            ->assertJsonPath('data.0.id', $better->id)->assertJsonPath('data.0.versions.count', 2);
        $better->forceFill(['audience' => Audience::SpecificPeople])->save();
        $this->getJson('/api/explore')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $original->id)->assertJsonMissingPath('data.0.versions');
    }

    public function test_near_explore_hashes_group_only_at_the_same_aspect_ratio(): void
    {
        $original = $this->galleryPhoto($this->alice, ['perceptual_hash' => $this->hash()]);
        $near = $this->galleryPhoto($this->bob, ['perceptual_hash' => $this->hash(3)], ['width' => 2000, 'height' => 2000]);
        $cropped = $this->galleryPhoto(User::factory()->approved()->create(), ['perceptual_hash' => $this->hash(1)], ['width' => 1600, 'height' => 900]);
        $unknownShape = $this->galleryPhoto(User::factory()->approved()->create(), ['perceptual_hash' => $this->hash()], null);
        $knownShape = $this->galleryPhoto(User::factory()->approved()->create(), ['perceptual_hash' => $this->hash(1)], ['width' => 500, 'height' => 500]);

        $this->assertSame($original->ulid, $near->fresh()->version_group_ulid);
        $this->assertSame($cropped->ulid, $cropped->fresh()->version_group_ulid);
        $this->assertSame($unknownShape->ulid, $unknownShape->fresh()->version_group_ulid);
        // A photo without recorded dimensions is no near-match candidate either.
        $this->assertSame($original->ulid, $knownShape->fresh()->version_group_ulid);
        $this->actingAs($this->viewer)->getJson('/api/explore')->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonFragment(['id' => $near->id, 'versions' => ['count' => 3]]);
    }

    public function test_bylines_list_who_shared_the_versions_without_naming_a_separate_personas_owner(): void
    {
        $moth = Character::factory()->for($this->bob)->create(['display_name' => 'Moth', 'is_linked' => false]);
        $this->galleryPhoto($this->alice, ['file_hash' => 'same']);
        $this->galleryPhoto($this->bob, ['file_hash' => 'same', 'character_id' => $moth->id], ['width' => 2000, 'height' => 2000]);

        $this->actingAs($this->viewer)->getJson('/api/explore')->assertOk()->assertJsonMissingPath('data.0.versions.uploaders');
        app(SettingsService::class)->setExploreShowsUploader(true);
        $response = $this->getJson('/api/explore')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.byline.display_name', 'Moth')
            ->assertJsonPath('data.0.versions.count', 2)
            ->assertJsonPath('data.0.versions.uploaders.0.display_name', 'Moth')
            ->assertJsonPath('data.0.versions.uploaders.0.href', "/c/{$moth->ulid}")
            ->assertJsonPath('data.0.versions.uploaders.1.display_name', 'Alice')
            ->assertJsonCount(2, 'data.0.versions.uploaders');
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('Bob Private', $body);
        $this->assertStringNotContainsString('Bob Real Name', $body);
        $this->assertStringNotContainsString("/users/{$this->bob->id}", $body);
    }

    public function test_explore_collapses_before_paginating(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->galleryPhoto($this->alice, ['file_hash' => 'photo-'.$i, 'created_at' => now()->subMinutes($i)]);
            $this->galleryPhoto($this->bob, ['file_hash' => 'photo-'.$i, 'created_at' => now()->subMinutes($i)], ['width' => 2000, 'height' => 2000]);
        }
        $first = $this->actingAs($this->viewer)->getJson('/api/explore?page=1')->assertOk()
            ->assertJsonCount(24, 'data')->assertJsonPath('meta.total', 25)->assertJsonPath('data.0.versions.count', 2);
        $last = $this->getJson('/api/explore?page=2')->assertOk()->assertJsonCount(1, 'data');
        $ids = [...array_column($first->json('data'), 'id'), ...array_column($last->json('data'), 'id')];
        $this->assertCount(25, array_unique($ids));
        $this->assertSame(Media::query()->where('user_id', $this->bob->id)->pluck('id')->sort()->values()->all(), collect($ids)->sort()->values()->all());
    }

    public function test_moving_a_photo_into_an_event_leaves_its_explore_group(): void
    {
        $public = $this->galleryPhoto($this->alice, ['file_hash' => 'same']);
        $copy = $this->galleryPhoto($this->bob, ['file_hash' => 'same']);
        $this->assertSame($public->ulid, $copy->fresh()->version_group_ulid);

        $copy->refresh()->forceFill(['purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false])->save();
        $this->assertSame($copy->ulid, $copy->fresh()->version_group_ulid);
    }

    public function test_the_backfill_groups_photos_shared_before_and_never_regroups_them(): void
    {
        $original = $this->eventPhoto($this->alice, ['file_hash' => 'same']);
        $copy = $this->eventPhoto($this->bob, ['file_hash' => 'same'], ['width' => 2000, 'height' => 2000]);
        $explore = $this->galleryPhoto($this->alice, ['file_hash' => 'gallery']);
        $private = $this->galleryPhoto($this->bob, ['file_hash' => 'gallery', 'audience' => Audience::SpecificPeople]);
        Media::query()->update(['version_group_ulid' => null]);

        $this->artisan('media:group-photo-versions')->expectsOutput('Grouped 3 photo(s).')->assertSuccessful();
        $this->assertNotNull($original->fresh()->version_group_ulid);
        $this->assertSame($original->fresh()->version_group_ulid, $copy->fresh()->version_group_ulid);
        $this->assertSame($explore->ulid, $explore->fresh()->version_group_ulid);
        $this->assertNull($private->fresh()->version_group_ulid);
        $this->artisan('media:group-photo-versions')->expectsOutput('Grouped 0 photo(s).')->assertSuccessful();
    }
}
