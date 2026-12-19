<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\MediaTag;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventTagsTest extends TestCase
{
    use RefreshDatabase;

    private const EDIT = '/api/admin/events/media/tags';

    private User $admin;

    private User $owner;

    private User $guest;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        $this->admin = User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create();
        $this->guest = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/photo');
        });
    }

    private function photo(?Event $event = null, ?User $owner = null): Media
    {
        return Media::factory()->for($owner ?? $this->owner)->approved()->preparedForReview()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => ($event ?? $this->event)->id, 'discoverable' => false, 'announce_on_approval' => false,
        ]);
    }

    private function edit(array $body, int $count): void
    {
        $token = $this->actingAs($this->admin)->postJson(self::EDIT, $body)->assertOk()->assertJsonPath('data.changed', $count)->json('data.confirmation');
        $this->postJson(self::EDIT, $body + ['confirmation' => $token])->assertOk()->assertJsonPath('data.changed', $count);
        $this->postJson(self::EDIT, $body + ['confirmation' => $token])->assertConflict();
    }

    public function test_admin_can_manage_shortcuts_and_retire_unused_custom_tags(): void
    {
        $url = '/api/admin/media-tags';
        $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonPath('data.0.slug', 'official');
        $fields = ['name' => 'Evening', 'promoted' => false];
        $id = $this->postJson($url, $fields)->assertCreated()->json('data.id');
        $this->putJson($url.'/'.$id, [...$fields, 'promoted' => true])->assertOk()->assertJsonPath('data.promoted', true);
        $this->putJson($url.'/'.$id, ['name' => 'Reception', 'promoted' => true])->assertOk()->assertJsonPath('data.slug', 'reception');
        $this->deleteJson($url.'/'.$id)->assertOk();
        $this->assertDatabaseCount('media_tags', 1);
    }

    public function test_labels_are_site_wide_but_their_use_is_visible_only_with_the_media(): void
    {
        $photo = $this->photo();
        $other = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $private = $this->photo($other);
        $this->actingAs($this->guest)->getJson('/api/admin/media-tags')->assertForbidden();
        $this->postJson(self::EDIT, [])->assertForbidden();
        $this->getJson('/api/events/media')->assertOk()->assertJsonCount(0, 'tags');
        $this->actingAs($this->admin)->postJson('/api/admin/media-tags', ['name' => 'Ceremony', 'promoted' => true])->assertCreated();
        $this->postJson('/api/admin/media-tags', ['name' => 'OFFICIAL', 'promoted' => true])->assertUnprocessable();
        $this->postJson('/api/admin/media-tags', ['name' => 'Community', 'promoted' => true])->assertUnprocessable();
        $this->deleteJson('/api/admin/media-tags/'.MediaTag::whereSlug('official')->firstOrFail()->id)->assertForbidden();
        $body = ['action' => 'add', 'scope' => 'selected', 'label' => 'ceremony', 'files' => [$private->ulid]];
        $this->edit($body, 1);
        $this->actingAs($this->guest)->getJson('/api/events/media')->assertOk()->assertJsonCount(0, 'tags');
        $this->getJson('/api/events/media?tag=ceremony')->assertJsonCount(0, 'data');
        $this->edit([...$body, 'files' => [$photo->ulid, $private->ulid]], 1);
        $this->deleteJson('/api/admin/media-tags/'.MediaTag::whereSlug('ceremony')->firstOrFail()->id)->assertConflict();
        $this->actingAs($this->guest)->getJson('/api/events/media?tag=ceremony')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('tags.0.promoted', true)->assertJsonPath('data.0.tags.0.name', 'Ceremony');
        $this->getJson('/api/events/media/'.$photo->ulid)->assertOk()->assertJsonPath('data.tags.0.slug', 'ceremony');
    }

    public function test_a_tag_only_on_deleted_uploads_can_be_deleted(): void
    {
        $photo = $this->photo();
        $this->actingAs($this->admin)->postJson('/api/admin/media-tags', ['name' => 'Ceremony', 'promoted' => false])->assertCreated();
        $tag = MediaTag::whereSlug('ceremony')->firstOrFail();
        $this->edit(['action' => 'add', 'scope' => 'selected', 'label' => 'ceremony', 'files' => [$photo->ulid]], 1);

        $this->deleteJson('/api/admin/media-tags/'.$tag->id)->assertConflict();

        // Deleted uploads stay in the table, but nobody can reach them to untag them.
        $photo->delete();
        $this->assertSoftDeleted($photo);
        $this->deleteJson('/api/admin/media-tags/'.$tag->id)->assertOk();
        $this->assertDatabaseMissing('media_tags', ['id' => $tag->id]);
        $this->assertDatabaseMissing('media_tag_assignments', ['media_tag_id' => $tag->id]);
    }

    public function test_source_filter_runs_before_versions_and_does_not_relabel_a_guest_copy(): void
    {
        $official = $this->photo();
        $guest = $this->photo(null, $this->guest);
        DB::table('media')->whereIn('id', [$official->id, $guest->id])->update(['version_group_ulid' => (string) Str::ulid()]);
        $this->actingAs($this->guest)->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data');
        $body = ['action' => 'add', 'scope' => 'selected', 'files' => [$official->ulid], 'label' => 'official'];
        $this->edit($body, 1);
        $this->actingAs($this->guest)->getJson('/api/events/media?source=official')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $official->ulid)->assertJsonPath('data.0.tags.0.name', 'Official');
        $this->getJson('/api/events/media?source=community')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $guest->ulid)->assertJsonCount(0, 'data.0.tags');
        $this->edit([...$body, 'action' => 'remove'], 1);
        $this->actingAs($this->guest)->getJson('/api/events/media')->assertJsonCount(0, 'tags');
    }

    public function test_matching_selection_spans_pages_and_rechecks_the_uploader_and_membership_before_applying(): void
    {
        for ($i = 0; $i < 27; $i++) {
            $this->photo();
        }
        $this->photo(null, $this->guest);
        $body = ['scope' => 'matching', 'event_ulid' => $this->event->ulid, 'attendee_id' => $this->owner->id, 'action' => 'add', 'label' => 'official'];
        $token = $this->actingAs($this->admin)->postJson(self::EDIT, $body)->assertOk()->assertJsonPath('data.matched', 27)->json('data.confirmation');
        $this->photo();
        $this->postJson(self::EDIT, $body + ['confirmation' => $token])->assertConflict();
        $this->assertDatabaseCount('media_tag_assignments', 0);
        $this->edit($body, 28);
        $this->edit($body, 0);
        $this->assertDatabaseCount('media_tag_assignments', 28);
        $this->actingAs($this->guest)->getJson('/api/events/media?source=official&page=2')->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_no_partial_edit_or_tagging_a_private_upload(): void
    {
        $photo = $this->photo();
        $private = Media::factory()->for($this->owner)->approved()->create(['purpose' => MediaPurpose::Chat]);
        $body = ['scope' => 'selected', 'action' => 'add', 'label' => 'official'];
        $this->actingAs($this->admin)->postJson(self::EDIT, $body + ['files' => [$photo->ulid, $private->ulid]])->assertConflict();
        $this->postJson(self::EDIT, $body)->assertUnprocessable();
        $this->postJson(self::EDIT, $body + ['files' => [$photo->ulid], 'confirmation' => Str::random(48)])->assertConflict();
        $this->assertDatabaseCount('media_tag_assignments', 0);
    }
}
