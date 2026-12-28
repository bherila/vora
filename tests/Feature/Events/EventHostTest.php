<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Block;
use App\Models\Event;
use App\Models\EventMediaPin;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use App\Services\Events\EventAccess;
use App\Services\FileStorageService;
use App\Services\Media\MediaObjectService;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A host runs one Event: its guests, its review queue and its pins, and nothing else. */
class EventHostTest extends TestCase
{
    use RefreshDatabase;

    private const CANNOT_ADD = 'No account with that email can be added yet. Ask them to sign in here first. New accounts may also need approval from a site administrator.';

    private User $admin;

    private User $host;

    private User $guest;

    private Event $event;

    private Event $other;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true, 'instance.modules.favorites' => true]);
        Notification::fake();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://storage.example.test/original');
        });
        $this->admin = User::factory()->admin()->approved()->create();
        $this->host = User::factory()->approved()->create(['display_name' => 'Harper Host']);
        $this->guest = User::factory()->approved()->create(['display_name' => 'Gale Guest']);
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $this->event->members()->attach([$this->host->id => ['is_host' => true], $this->guest->id => ['is_host' => false]]);
        $this->other = Event::create(['name' => 'Other wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
    }

    /** @param array<string, mixed> $attributes */
    private function upload(array $attributes = []): Media
    {
        $media = Media::factory()->for($this->guest)->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false,
            'upload_status' => 'ready', 'moderation_status' => ModerationStatus::Pending, 'size_bytes' => 8, ...$attributes,
        ]);
        Storage::disk($media->disk)->put($media->object_key, 'photo bytes');

        return $media;
    }

    /** @return array<string, mixed> */
    private function decision(Media $media, string $action = 'approve'): array
    {
        return ['action' => $action, 'review_version' => $media->reviewVersion()];
    }

    public function test_only_a_current_host_or_an_administrator_manages_an_event(): void
    {
        $access = app(EventAccess::class);
        $manages = fn (User $who, Event $event): array => [
            $access->canManage($who, $event->fresh()),
            $access->canManage($who, $event->fresh()->load('members:id')),
            $access->canManage($who, $event->fresh()->load('hosts:id')),
            $access->managedBy(Event::query(), $who)->whereKey($event->id)->exists(),
        ];
        $this->assertSame([true, true, true, true], $manages($this->host, $this->event));
        $this->assertSame([true, true, true, true], $manages($this->admin, $this->event));
        $this->assertSame([false, false, false, false], $manages($this->guest, $this->event));
        $this->assertSame([false, false, false, false], $manages($this->host, $this->other));
        $this->host->forceFill(['is_disabled' => true])->save();
        $this->assertSame([false, false, false, false], $manages($this->host->fresh(), $this->event));
    }

    public function test_host_sees_their_event_as_manageable_but_not_editable_and_no_member_ids(): void
    {
        $events = collect($this->actingAs($this->host)->getJson('/api/events')->assertOk()->json('data'))->keyBy('ulid');
        $this->assertTrue($events[$this->event->ulid]['can_manage']);
        $this->assertFalse($events[$this->event->ulid]['can_edit']);
        $this->assertFalse($events[$this->other->ulid]['can_manage']);
        $this->assertArrayNotHasKey('member_ids', $events[$this->event->ulid]);
        $this->assertArrayNotHasKey('host_ids', $events[$this->event->ulid]);
        $this->getJson('/api/events/settings')->assertJsonPath('data.is_admin', false)->assertJsonPath('data.can_review', true);
        $this->actingAs($this->guest)->getJson('/api/events/settings')->assertJsonPath('data.can_review', false)->assertJsonPath('data.pending_review_count', null);
    }

    public function test_host_reaches_no_administrator_surface(): void
    {
        $photo = $this->upload();
        $this->actingAs($this->host);
        foreach (['/admin', '/events/new', "/events/{$this->event->ulid}/edit", '/events/organizer', '/admin/users', '/admin/media'] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->getJson('/api/admin/events/attendees')->assertForbidden();
        $this->patchJson("/api/admin/events/{$this->event->ulid}", ['name' => 'Mine', 'host_ids' => [$this->guest->id]])->assertForbidden();
        $this->postJson("/api/admin/media/{$photo->id}/moderate", $this->decision($photo))->assertForbidden();
        $this->getJson("/api/admin/media/{$photo->ulid}/access")->assertForbidden();
        $this->assertSame('Wedding', $this->event->fresh()->name);
    }

    public function test_host_reviews_only_uploads_waiting_in_their_own_event(): void
    {
        $mine = $this->upload();
        $elsewhere = $this->upload(['event_id' => $this->other->id]);
        $own = $this->upload(['event_id' => $this->other->id, 'user_id' => $this->host->id]);
        $draft = $this->upload(['submitted_at' => null]);

        $queue = $this->actingAs($this->host)->getJson('/api/events/media?review=1')->assertOk();
        $this->assertSame([$mine->ulid], $queue->json('data.*.ulid'));
        $queue->assertJsonPath('data.0.review.review_url', "/api/events/media/{$mine->ulid}/review")
            ->assertJsonPath('data.0.review.rejects_copies', false)->assertJsonPath('data.0.url', 'https://storage.example.test/view');
        $this->getJson('/api/events/settings')->assertJsonPath('data.pending_review_count', 1);
        // The gallery itself still shows published media only.
        $this->assertNotContains($mine->ulid, $this->getJson('/api/events/media')->json('data.*.ulid'));
        $this->getJson("/api/events/media/{$mine->ulid}")->assertOk()->assertJsonPath('data.review.pending', true)
            ->assertJsonPath('data.can_save_to_library', false);

        foreach ([$elsewhere, $own, $draft] as $media) {
            $this->postJson("/api/events/media/{$media->ulid}/review", $this->decision($media))->assertNotFound();
            $this->assertTrue($media->fresh()->isPendingReview());
        }
        $this->getJson("/api/events/media/{$elsewhere->ulid}")->assertNotFound();
        $this->getJson("/api/events/media/{$draft->ulid}")->assertNotFound();

        $this->actingAs($this->guest)->getJson('/api/events/media?review=1')->assertForbidden();
        $this->postJson("/api/events/media/{$mine->ulid}/review", $this->decision($mine))->assertNotFound();
    }

    public function test_host_approval_publishes_the_reviewed_version_once(): void
    {
        $photo = $this->upload();
        $path = "/api/events/media/{$photo->ulid}/review";
        $this->actingAs($this->host)->postJson($path, ['action' => 'approve'])->assertUnprocessable();
        $this->postJson($path, ['action' => 'hide'] + $this->decision($photo))->assertUnprocessable();
        $this->postJson($path, ['action' => 'approve', 'review_version' => 'stale'])->assertConflict()
            ->assertJsonPath('code', 'review_version_changed')->assertJsonMissingPath('data');
        $this->postJson($path, $this->decision($photo))->assertOk()->assertExactJson(['success' => true]);
        $photo->refresh();
        $this->assertTrue($photo->isApprovedContent());
        $this->assertSame($this->host->id, $photo->moderated_by_user_id);
        $this->assertNotNull($photo->reviewed_object_key);
        // Decided uploads leave the host's hands.
        $this->postJson($path, $this->decision($photo, 'reject'))->assertNotFound();
        $this->assertTrue($photo->fresh()->isApprovedContent());
    }

    public function test_host_rejection_leaves_other_uploads_of_the_same_original_alone(): void
    {
        $key = MediaObject::VERIFIED_PREFIX.'shared.jpg';
        app(MediaObjectService::class)->register('photos', $key, 'original', 8)->forceFill(['sha256' => hash('sha256', 'photo bytes')])->save();
        $same = ['disk' => 'photos', 'object_key' => $key];
        $mine = $this->upload($same);
        $again = $this->upload($same);
        $theirs = $this->upload([...$same, 'event_id' => $this->other->id, 'user_id' => $this->admin->id]);
        $this->assertSame($mine->fresh()->original_object_id, $theirs->fresh()->original_object_id);
        $this->actingAs($this->host)->postJson("/api/events/media/{$mine->ulid}/review", $this->decision($mine, 'reject') + ['notes' => 'Blurry'])->assertOk();
        $this->assertTrue($mine->fresh()->isRejected());
        $this->assertSame('Blurry', $mine->fresh()->moderation_notes);
        $this->assertTrue($theirs->fresh()->isPendingReview());
        $this->assertNull(MediaObject::query()->findOrFail($mine->fresh()->original_object_id)->taken_down_at);

        // An administrator's rejection is still site-wide.
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$again->id}/moderate", $this->decision($again->fresh(), 'reject'))->assertOk();
        $this->assertTrue($theirs->fresh()->isRejected());
    }

    public function test_host_cannot_approve_a_file_an_administrator_rejected(): void
    {
        $hash = str_repeat('a', 64);
        $rejected = $this->upload(['event_id' => $this->other->id, 'file_hash' => $hash, 'moderation_status' => ModerationStatus::Rejected]);
        $rejected->forceFill(['moderated_by_user_id' => $this->admin->id])->save();
        $photo = $this->upload(['file_hash' => $hash]);
        $path = "/api/events/media/{$photo->ulid}/review";
        $this->actingAs($this->host)->postJson($path, $this->decision($photo))->assertConflict()
            ->assertJsonPath('message', 'A site administrator needs to review this upload.');
        $this->assertTrue($photo->fresh()->isPendingReview());

        // Another host's decision does not bind this one.
        $rejected->forceFill(['moderated_by_user_id' => $this->guest->id])->save();
        $this->postJson($path, $this->decision($photo))->assertOk();
    }

    public function test_a_blocked_uploader_is_left_to_administrators(): void
    {
        $photo = $this->upload();
        Block::query()->create(['blocker_id' => $this->guest->id, 'blocked_user_id' => $this->host->id]);
        $this->actingAs($this->host)->getJson('/api/events/media?review=1')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/events/media/{$photo->ulid}/review", $this->decision($photo))->assertNotFound();
        $this->assertNotContains($this->guest->id, $this->getJson("/api/events/{$this->event->ulid}/guests")->json('data.*.id'));
        $this->actingAs($this->admin)->getJson('/api/events/media?review=1')->assertJsonCount(1, 'data');
    }

    public function test_only_organizers_may_play_a_video_awaiting_review(): void
    {
        $video = $this->upload(['type' => 'video', 'mime_type' => 'video/mp4', 'reviewed_object_key' => 'reviewed.mp4']);
        $this->assertTrue($this->host->can('review', $video));
        $this->assertFalse($this->host->can('view', $video));
        $this->assertFalse($this->guest->fresh()->can('review', $this->upload(['user_id' => $this->host->id])));
        $video->forceFill(['event_id' => $this->other->id])->save();
        $this->assertFalse($this->host->can('review', $video->fresh()));
        $this->actingAs($this->host)->getJson("/api/media/{$video->id}/hls/master.m3u8")->assertNotFound();
    }

    public function test_host_pins_in_their_own_event_only(): void
    {
        $pin = fn (Event $event): Media => $this->upload(['event_id' => $event->id, 'moderation_status' => ModerationStatus::Approved, 'reviewed_object_key' => "reviewed-{$event->id}.jpg"]);
        $mine = $pin($this->event);
        $elsewhere = $pin($this->other);
        $this->actingAs($this->host)->postJson("/api/events/{$this->event->ulid}/pins", ['action' => 'pin', 'files' => [$mine->ulid]])->assertOk();
        $this->postJson("/api/events/{$this->event->ulid}/pins", ['action' => 'pin', 'files' => [$elsewhere->ulid]])->assertUnprocessable();
        $this->postJson("/api/events/{$this->other->ulid}/pins", ['action' => 'pin', 'files' => [$elsewhere->ulid]])->assertForbidden();
        $this->actingAs($this->guest)->postJson("/api/events/{$this->event->ulid}/pins", ['action' => 'unpin', 'files' => [$mine->ulid]])->assertForbidden();
        $this->assertSame([$mine->id], EventMediaPin::query()->pluck('media_id')->all());
    }

    public function test_host_downloads_originals_like_any_organizer(): void
    {
        $photo = $this->upload(['moderation_status' => ModerationStatus::Approved, 'reviewed_object_key' => 'reviewed.jpg']);
        $photo->forceFill(['original_download' => 'block'])->save();
        $access = app(EventAccess::class);
        $this->assertTrue($access->canDownloadOriginal($this->host, $photo));
        $other = User::factory()->approved()->create();
        $this->event->members()->attach($other);
        $this->assertFalse($access->canDownloadOriginal($other, $photo->fresh()));
    }

    public function test_guest_list_names_people_without_contact_details(): void
    {
        $stranger = User::factory()->approved()->create();
        $response = $this->actingAs($this->host)->getJson("/api/events/{$this->event->ulid}/guests")->assertOk();
        $this->assertSame([$this->host->id, $this->guest->id], $response->json('data.*.id'));
        $response->assertJsonPath('data.0.is_host', true)->assertJsonPath('data.0.can_remove', false)
            ->assertJsonPath('data.1.is_host', false)->assertJsonPath('data.1.can_remove', true);
        $this->assertStringNotContainsString($this->guest->email, $response->getContent());
        $this->assertStringNotContainsString((string) $stranger->display_name, $response->getContent());
        // Searching reads the shown name alone, so it cannot test an address or a real name.
        $this->getJson("/api/events/{$this->event->ulid}/guests?search=gale")->assertJsonPath('data.*.id', [$this->guest->id]);
        $this->getJson("/api/events/{$this->event->ulid}/guests?search=".urlencode($this->guest->email))->assertJsonCount(0, 'data');

        $this->get("/events/{$this->event->ulid}/guests")->assertOk();
        $this->get("/events/{$this->other->ulid}/guests")->assertForbidden();
        $this->actingAs($this->guest)->get("/events/{$this->event->ulid}/guests")->assertForbidden();
        $this->getJson("/api/events/{$this->event->ulid}/guests")->assertForbidden();
        $this->actingAs($stranger)->getJson("/api/events/{$this->event->ulid}/guests")->assertNotFound();
    }

    public function test_host_adds_a_guest_by_email_and_every_refusal_reads_the_same(): void
    {
        $path = "/api/events/{$this->event->ulid}/guests";
        $new = User::factory()->approved()->create(['email' => 'new.guest@example.test']);
        $waiting = User::factory()->pendingApproval()->create();
        $blocker = User::factory()->approved()->create();
        Block::query()->create(['blocker_id' => $blocker->id, 'blocked_user_id' => $this->host->id]);

        $this->actingAs($this->host);
        foreach (['nobody@example.test', $waiting->email, $blocker->email] as $email) {
            $this->postJson($path, ['email' => $email])->assertUnprocessable()->assertJsonPath('message', self::CANNOT_ADD);
        }
        $this->postJson($path, ['email' => ' New.Guest@Example.test '])->assertCreated()
            ->assertExactJson(['success' => true, 'data' => ['id' => $new->id, 'display_name' => $new->display_name]]);
        $this->postJson($path, ['email' => 'new.guest@example.test'])->assertCreated();
        $this->assertTrue($this->event->members()->whereKey($new->id)->exists());
        $this->assertFalse($this->event->hosts()->whereKey($new->id)->exists());

        $log = AuthAuditLog::query()->where('event', AdminActivityLog::EVENT_ACCESS_CHANGED)->get();
        $this->assertCount(1, $log);
        $this->assertSame([$new->id, $this->host->id], [$log[0]->user_id, $log[0]->acting_user_id]);

        // Adding a host again keeps the role.
        $this->postJson($path, ['email' => $this->host->email])->assertCreated();
        $this->assertTrue($this->event->hosts()->whereKey($this->host->id)->exists());

        $this->other->members()->attach($this->host, ['is_host' => true]);
        $this->postJson("/api/events/{$this->other->ulid}/guests", ['email' => $new->email])->assertUnprocessable()
            ->assertJsonPath('message', 'Everyone with an approved account can already see this event.');
    }

    public function test_host_removes_guests_but_not_hosts(): void
    {
        $path = "/api/events/{$this->event->ulid}/guests";
        $second = User::factory()->approved()->create();
        $this->event->members()->attach($second, ['is_host' => true]);
        $stranger = User::factory()->approved()->create();
        $this->actingAs($this->host);
        $this->deleteJson("{$path}/{$stranger->id}")->assertNotFound();
        $this->deleteJson("{$path}/{$second->id}")->assertUnprocessable();
        $this->deleteJson("{$path}/{$this->guest->id}")->assertOk();
        $this->assertEqualsCanonicalizing([$this->host->id, $second->id], $this->event->members()->pluck('users.id')->all());
        $this->actingAs($this->guest)->getJson("/api/events/{$this->event->ulid}/pins")->assertNotFound();
        $this->actingAs($this->admin)->deleteJson("{$path}/{$second->id}")->assertOk();
        $this->assertFalse(app(EventAccess::class)->canManage($second, $this->event->fresh()));
    }

    public function test_administrators_choose_hosts_with_the_event_form(): void
    {
        $path = "/api/admin/events/{$this->event->ulid}";
        $second = User::factory()->approved()->create();
        $waiting = User::factory()->pendingApproval()->create();
        $this->actingAs($this->admin)->patchJson($path, ['host_ids' => [$waiting->id]])->assertUnprocessable();
        $this->patchJson($path, ['member_ids' => [$this->guest->id], 'host_ids' => [$second->id]])->assertOk()
            ->assertJsonPath('data.host_ids', [$second->id]);
        $this->assertEqualsCanonicalizing([$this->guest->id, $second->id], $this->event->members()->pluck('users.id')->all());

        // A page opened before hosts existed says nothing about them, and removes none.
        $this->patchJson($path, ['visibility' => 'everyone', 'member_ids' => []])->assertOk();
        $this->assertSame([$second->id], $this->event->members()->pluck('users.id')->all());
        $this->assertTrue(app(EventAccess::class)->canManage($second, $this->event->fresh()));

        $this->patchJson($path, ['host_ids' => []])->assertOk();
        $this->assertFalse(app(EventAccess::class)->canManage($second, $this->event->fresh()));

        $changes = AuthAuditLog::query()->where('event', AdminActivityLog::EVENT_HOST_CHANGED)->orderBy('id')->get()
            ->map(fn (AuthAuditLog $row): array => [$row->user_id, array_keys($row->metadata['admin'])[0]])->all();
        $this->assertSame([[$this->host->id, 'removed'], [$second->id, 'added'], [$second->id, 'removed']], $changes);
    }

    public function test_manage_attendees_and_plain_guests_do_not_grant_the_role(): void
    {
        $this->actingAs($this->admin)->putJson("/api/admin/events/attendees/{$this->host->id}/access", ['event_ulids' => [$this->event->ulid]])->assertOk();
        $this->assertTrue($this->event->hosts()->whereKey($this->host->id)->exists());
        $this->putJson("/api/admin/events/attendees/{$this->host->id}/access", ['event_ulids' => []])->assertOk();
        $this->putJson("/api/admin/events/attendees/{$this->host->id}/access", ['event_ulids' => [$this->event->ulid]])->assertOk();
        $this->assertFalse($this->event->hosts()->whereKey($this->host->id)->exists());
        $this->assertSame(0, (int) DB::table('event_user')->where('user_id', $this->guest->id)->value('is_host'));
    }
}
