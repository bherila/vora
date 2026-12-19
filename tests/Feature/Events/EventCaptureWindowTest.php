<?php

namespace Tests\Feature\Events;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventCaptureWindow;
use App\Services\FileStorageService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The per-Event capture-time rule (docs/event-instances.md, "Only photos
 * taken during the Event"): off by default, set on the Event form, checked
 * wherever media enter an Event, never for admins or files without a time.
 */
class EventCaptureWindowTest extends TestCase
{
    use RefreshDatabase;

    /** Dec 5, 2026, 9:00 AM – Dec 6, 2026, 11:00 PM in Los Angeles. */
    private const STARTS = '2026-12-05T17:00:00Z';

    private const ENDS = '2026-12-07T07:00:00Z';

    private User $admin;

    private User $guest;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-10T00:00:00Z');
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
        $this->admin = User::factory()->admin()->create(['id' => 100]);
        $this->guest = User::factory()->approved()->create(['library_enabled' => true]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function event(?int $hours = 3, array $attributes = []): Event
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles',
            'starts_at' => self::STARTS, 'ends_at' => self::ENDS, 'capture_window_hours' => $hours, ...$attributes]);
        $event->members()->attach([$this->guest->id, $this->admin->id]);

        return $event;
    }

    /** POST /api/events/{event}/uploads, which reserves Event media directly. */
    private function direct(User $user, Event $event, ?string $capturedAt, string $name = 'photo.jpg'): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/events/'.$event->ulid.'/uploads', [
            'type' => 'photo', 'filename' => $name, 'content_type' => 'image/jpeg', 'size' => 8,
            'file_hash' => hash('sha256', $name.$capturedAt), ...($capturedAt === null ? [] : ['captured_at' => $capturedAt]),
        ]);
    }

    /** POST /api/uploads: a private upload meant for the Event, shared on Submit. */
    private function reserve(User $user, ?Event $event, ?string $capturedAt, array $overrides = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/uploads', [
            'type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'file_hash' => hash('sha256', (string) Str::uuid()), 'upload_batch' => (string) Str::uuid(),
            'destination' => $event === null ? null : ['kind' => 'event', 'ulid' => $event->ulid],
            ...($capturedAt === null ? [] : ['captured_at' => $capturedAt]), ...$overrides,
        ]);
    }

    private function draft(User $owner, ?string $reported, string $batch): Media
    {
        return Media::factory()->for($owner)->approved()->unsubmitted()->create([
            'upload_batch' => $batch, 'file_hash' => bin2hex(random_bytes(32)), 'reported_captured_at' => $reported,
        ]);
    }

    /** @param  list<Media>  $media */
    private function submit(User $owner, Event $event, string $batch, array $media): TestResponse
    {
        return $this->actingAs($owner)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $batch,
            'destination' => ['kind' => 'event', 'ulid' => $event->ulid],
            'media_ulids' => array_map(fn (Media $file): string => $file->ulid, $media),
        ]);
    }

    public function test_the_rule_is_off_by_default(): void
    {
        $event = $this->event(null);

        $this->direct($this->guest, $event, '2026-11-20T12:00:00')->assertCreated();
        $this->reserve($this->guest, $event, '2026-11-20T12:00:00')->assertCreated();
        $this->assertNull(app(EventCaptureWindow::class)->window($event));
        $this->actingAs($this->admin)->postJson('/api/admin/events', ['name' => 'Shower', 'timezone' => 'UTC'])
            ->assertCreated()->assertJsonPath('data.capture_window_hours', null)->assertJsonPath('data.capture_window', null);
    }

    public function test_direct_event_uploads_inside_the_window_and_its_margin_are_accepted(): void
    {
        $event = $this->event();

        // Offset-less EXIF times are read in the Event's time zone: 6:00 AM
        // there is exactly three hours before the start, 2:00 AM the next
        // day three hours after the end.
        foreach (['2026-12-05T06:00:00', '2026-12-06T12:00:00', '2026-12-07T02:00:00', '2026-12-07T10:00:00Z'] as $index => $time) {
            $this->direct($this->guest, $event, $time, "in-$index.jpg")->assertCreated()->assertJsonPath('upload_url', 'https://storage.example.test/upload');
        }
        $this->assertSame(4, Media::query()->where('event_id', $event->id)->count());
    }

    public function test_direct_event_uploads_outside_the_window_are_refused_before_a_url_is_signed(): void
    {
        $event = $this->event();
        $this->partialMock(FileStorageService::class, fn ($mock) => $mock->shouldNotReceive('getSignedUploadUrl'));

        $this->direct($this->guest, $event, '2026-12-05T05:59:59')->assertUnprocessable()
            ->assertJsonPath('code', EventCaptureWindow::CODE)
            ->assertJsonPath('message', 'Taken Dec 5, 2026, 5:59 AM, outside this Event (Dec 5, 2026, 9:00 AM – Dec 6, 2026, 11:00 PM, with 3 hours either side).')
            ->assertJsonMissingPath('upload_url');
        $this->direct($this->guest, $event, '2026-12-07T02:00:01')->assertUnprocessable()->assertJsonPath('code', EventCaptureWindow::CODE);
        // 6:00 AM in UTC is 10:00 PM the evening before in Los Angeles.
        $this->direct($this->guest, $event, '2026-12-05T06:00:00Z')->assertUnprocessable();
        $this->direct($this->guest, $event, '2026-11-20T12:00:00')->assertUnprocessable()
            ->assertJsonPath('message', 'Taken Nov 20, 2026, outside this Event (Dec 5–6, 2026, with 3 hours either side).');
        $this->assertSame(0, Media::query()->count());
    }

    public function test_a_file_without_a_capture_time_is_accepted(): void
    {
        $event = $this->event();

        $this->direct($this->guest, $event, null)->assertCreated();
        // A time the server cannot use counts as none.
        $this->direct($this->guest, $event, '2026:11:20 12:00:00', 'junk.jpg')->assertCreated();
        $this->reserve($this->guest, $event, null)->assertCreated();
    }

    public function test_a_zero_margin_uses_the_event_dates_exactly(): void
    {
        $event = $this->event(0);

        $this->direct($this->guest, $event, '2026-12-05T09:00:00', 'start.jpg')->assertCreated();
        $this->direct($this->guest, $event, '2026-12-06T23:00:00', 'end.jpg')->assertCreated();
        $this->direct($this->guest, $event, '2026-12-06T23:00:01', 'late.jpg')->assertUnprocessable()
            ->assertJsonPath('message', 'Taken Dec 6, 2026, 11:00 PM, outside this Event (Dec 5, 2026, 9:00 AM – Dec 6, 2026, 11:00 PM).');
    }

    public function test_admins_are_exempt(): void
    {
        $event = $this->event();
        $batch = (string) Str::uuid();

        $this->direct($this->admin, $event, '2026-11-20T12:00:00')->assertCreated();
        $this->reserve($this->admin, $event, '2026-11-20T12:00:00')->assertCreated();
        $draft = $this->draft($this->admin, '2026-11-20T12:00:00', $batch);
        $this->submit($this->admin, $event, $batch, [$draft])->assertOk();
        $this->assertSame(MediaPurpose::Event, $draft->fresh()->purpose);
    }

    public function test_a_private_upload_for_the_event_is_refused_at_reserve_and_other_destinations_are_untouched(): void
    {
        $event = $this->event();

        $this->reserve($this->guest, $event, '2026-11-20T12:00:00')->assertUnprocessable()
            ->assertJsonPath('code', EventCaptureWindow::CODE)->assertJsonMissingPath('upload_url');
        $this->assertSame(0, Media::query()->count());
        $this->reserve($this->guest, $event, '2026-12-06T12:00:00')->assertCreated();
        // The profile, the Library and a destination not chosen yet never check it.
        $this->reserve($this->guest, null, '2026-11-20T12:00:00', ['destination' => ['kind' => 'profile']])->assertCreated();
        $this->reserve($this->guest, null, '2026-11-20T12:00:00', ['destination' => ['kind' => 'collection', 'ulid' => null]])->assertCreated();
        $this->reserve($this->guest, null, '2026-11-20T12:00:00')->assertCreated();
        $this->assertSame(4, Media::query()->count());
    }

    public function test_a_chat_photo_is_untouched(): void
    {
        config(['instance.modules.chat' => true, 'instance.modules.following' => false]);
        $other = User::factory()->approved()->create();
        // Chat is offered to people who share an Event.
        $this->event()->members()->attach($other->id);
        $this->actingAs($this->guest)->postJson("/api/chat/requests/{$other->public_ulid}/ask")->assertOk();
        $thread = $this->actingAs($other)->postJson("/api/chat/requests/{$this->guest->public_ulid}/accept")->assertOk()->json('data.conversation');

        $this->reserve($this->guest, null, '2026-11-20T12:00:00', ['chat_conversation' => $thread])->assertCreated();
        $this->assertSame(MediaPurpose::Chat, Media::query()->sole()->purpose);
    }

    public function test_submit_refuses_drafts_taken_outside_the_window_and_leaves_them_private(): void
    {
        $event = $this->event();
        $batch = (string) Str::uuid();
        $inside = $this->draft($this->guest, '2026-12-05T07:00:00', $batch);
        $untimed = $this->draft($this->guest, null, $batch);
        $outside = $this->draft($this->guest, '2026-12-08T12:00:00', $batch);

        $this->submit($this->guest, $event, $batch, [$inside, $untimed, $outside])->assertUnprocessable()
            ->assertJsonValidationErrors(['media_ulids.2' => 'Taken Dec 8, 2026, outside this Event (Dec 5–6, 2026, with 3 hours either side).'])
            ->assertJsonMissingValidationErrors(['media_ulids.0', 'media_ulids.1']);
        // All or nothing: every file is still a private draft.
        foreach ([$inside, $untimed, $outside] as $file) {
            $file->refresh();
            $this->assertSame(MediaPurpose::Gallery, $file->purpose);
            $this->assertNull($file->submitted_at);
            $this->assertSame(Audience::SpecificPeople, $file->audience);
        }

        $this->submit($this->guest, $event, $batch, [$inside, $untimed])->assertOk();
        $this->assertSame(MediaPurpose::Event, $inside->fresh()->purpose);
        $this->assertSame('2026-12-05 15:00:00', $inside->fresh()->captured_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(MediaPurpose::Event, $untimed->fresh()->purpose);
        $this->assertNull($outside->fresh()->submitted_at);
    }

    public function test_the_event_draft_check_names_drafts_outside_the_window(): void
    {
        $event = $this->event();
        $inside = $this->draft($this->guest, '2026-12-06T12:00:00', 'a');
        $outside = $this->draft($this->guest, '2026-11-20T12:00:00', 'a');
        $body = ['destination' => ['kind' => 'event', 'ulid' => $event->ulid], 'draft_ulids' => [$inside->ulid, $outside->ulid]];

        $this->actingAs($this->guest)->postJson('/api/uploads/duplicates', $body)->assertOk()->assertExactJson([
            'already_in_event' => [],
            'outside_window' => [['ulid' => $outside->ulid, 'message' => 'Taken Nov 20, 2026, outside this Event (Dec 5–6, 2026, with 3 hours either side).']],
        ]);
        $this->actingAs($this->admin)->postJson('/api/uploads/duplicates', $body)->assertOk()->assertJsonPath('outside_window', []);
    }

    public function test_the_upload_agent_preview_names_refused_files_and_why(): void
    {
        $event = $this->event();
        $html = $this->actingAs($this->guest)->post('/uploads/agent/connect')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="agent-token"[^>]+value="([^"]+)"/', (string) $html, $matches));
        $inside = $this->draft($this->guest, '2026-12-06T12:00:00', (string) Str::uuid());
        $outside = $this->draft($this->guest, '2026-11-20T12:00:00', (string) Str::uuid());
        $call = fn (string $name, array $arguments): TestResponse => $this->postJson('/api/mcp/uploads', [
            'jsonrpc' => '2.0', 'method' => 'tools/call', 'params' => compact('name', 'arguments'), 'id' => 1,
        ], ['Authorization' => 'Bearer '.$matches[1]])->assertOk();

        $listed = json_decode((string) $call('list_destinations', [])->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(3, $listed['events'][0]['capture_window']['hours']);
        $refused = $call('preview_uploads', ['files' => [$inside->ulid, $outside->ulid], 'kind' => 'event', 'target' => $event->ulid])
            ->assertJsonPath('result.isError', true);
        $text = (string) $refused->json('result.content.0.text');
        $this->assertStringContainsString($outside->ulid.': Taken Nov 20, 2026, outside this Event', $text);
        $this->assertStringNotContainsString($inside->ulid, $text);
        $proposed = $call('preview_uploads', ['files' => [$inside->ulid], 'kind' => 'event', 'target' => $event->ulid]);
        $this->assertFalse($proposed->json('result.isError') ?? false, (string) $proposed->getContent());
        $this->assertNull($outside->fresh()->submitted_at);
    }

    public function test_event_payloads_show_the_setting_to_admins_and_the_window_to_attendees(): void
    {
        $event = $this->event();

        $attendee = $this->actingAs($this->guest)->getJson('/api/events')->assertOk()
            ->assertJsonPath('data.0.capture_window.hours', 3)
            ->assertJsonPath('data.0.capture_window.from', '2026-12-05T14:00:00+00:00')
            ->assertJsonPath('data.0.capture_window.to', '2026-12-07T10:00:00+00:00')
            ->assertJsonPath('data.0.capture_window.description', 'Dec 5–6, 2026, with 3 hours either side');
        $this->assertArrayNotHasKey('capture_window_hours', $attendee->json('data.0'));
        $this->actingAs($this->admin)->getJson('/api/events')->assertOk()
            ->assertJsonPath('data.0.capture_window_hours', 3)->assertJsonPath('data.0.capture_window', null);

        $page = $this->actingAs($this->guest)->get('/upload?event='.$event->ulid)->assertOk();
        $this->assertSame(3, $page->viewData('initialData')['upload']['events'][0]['capture_window']['hours']);
        $page = $this->actingAs($this->admin)->get('/upload?event='.$event->ulid)->assertOk();
        $this->assertNull($page->viewData('initialData')['upload']['events'][0]['capture_window']);
    }

    public function test_the_setting_needs_both_dates_and_is_bounded(): void
    {
        $this->actingAs($this->admin);
        $base = ['name' => 'Shower', 'timezone' => 'America/Los_Angeles'];
        $dates = ['starts_at' => self::STARTS, 'ends_at' => self::ENDS];

        $this->postJson('/api/admin/events', [...$base, 'capture_window_hours' => 3])->assertUnprocessable()->assertJsonValidationErrors('capture_window_hours');
        $this->postJson('/api/admin/events', [...$base, 'starts_at' => self::STARTS, 'capture_window_hours' => 3])->assertUnprocessable()->assertJsonValidationErrors('capture_window_hours');
        foreach ([-1, 49, 1.5, 'soon'] as $invalid) {
            $this->postJson('/api/admin/events', [...$base, ...$dates, 'capture_window_hours' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('capture_window_hours');
        }
        $this->postJson('/api/admin/events', [...$base, ...$dates, 'starts_at' => '1989-12-31T00:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/events', [...$base, ...$dates, 'ends_at' => '2101-01-01T00:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $ulid = $this->postJson('/api/admin/events', [...$base, ...$dates, 'capture_window_hours' => 48])->assertCreated()
            ->assertJsonPath('data.capture_window_hours', 48)->json('data.ulid');

        // An edit is checked against the dates the Event keeps.
        $this->patchJson('/api/admin/events/'.$ulid, ['ends_at' => null])->assertUnprocessable()->assertJsonValidationErrors('capture_window_hours');
        $this->patchJson('/api/admin/events/'.$ulid, ['capture_window_hours' => 0])->assertOk()->assertJsonPath('data.capture_window_hours', 0);
        $this->patchJson('/api/admin/events/'.$ulid, ['ends_at' => null, 'capture_window_hours' => null])->assertOk()->assertJsonPath('data.capture_window_hours', null);
        $this->patchJson('/api/admin/events/'.$ulid, ['capture_window_hours' => 3])->assertUnprocessable()->assertJsonValidationErrors('capture_window_hours');
        $this->actingAs($this->guest)->patchJson('/api/admin/events/'.$ulid, ['capture_window_hours' => 3])->assertForbidden();
    }

    public function test_move_checks_the_target_window_at_preview_and_confirmation_and_exempts_the_acting_admin(): void
    {
        $source = $this->event(null, ['timezone' => 'UTC']);
        $target = $this->event(0);
        $photo = Media::factory()->for($this->guest)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $source->id,
            'reported_captured_at' => '2026-12-05T09:00:00', 'captured_at' => '2026-12-05T09:00:00Z',
        ]);
        $url = '/api/events/media/organize';
        $body = ['action' => 'move', 'event' => $source->ulid, 'destination' => $target->ulid, 'files' => [$photo->ulid]];
        // The reported wall time is exactly at the start in the destination's time zone.
        $token = $this->actingAs($this->guest)->postJson($url, $body)->assertOk()->json('data.confirmation');
        $target->update(['starts_at' => '2026-12-05T18:00:00Z']);
        $this->postJson($url, $body + ['confirmation' => $token])->assertUnprocessable()->assertJsonPath('code', EventCaptureWindow::CODE);
        $this->postJson($url, $body)->assertUnprocessable();
        $this->assertSame($source->id, $photo->refresh()->event_id);

        $token = $this->actingAs($this->admin)->postJson($url, $body)->assertOk()->json('data.confirmation');
        $this->postJson($url, $body + ['confirmation' => $token])->assertOk();
        $this->assertSame($target->id, $photo->refresh()->event_id);
        $this->assertTrue($photo->captured_at->equalTo(self::STARTS));
    }

    public function test_folder_move_checks_legacy_capture_times_and_leaves_the_entire_folder_in_place(): void
    {
        $source = $this->event(null);
        $target = $this->event();
        foreach ([null, '2026-11-20T17:00:00Z'] as $index => $capturedAt) {
            Media::factory()->for($this->guest)->approved()->create([
                'purpose' => MediaPurpose::Event, 'event_id' => $source->id, 'source_path' => "Folder/$index.jpg",
                'reported_captured_at' => null, 'captured_at' => $capturedAt,
            ]);
        }
        $this->actingAs($this->guest)->postJson('/api/events/media/organize', [
            'action' => 'move', 'event' => $source->ulid, 'destination' => $target->ulid, 'folder' => 'Folder',
        ])->assertUnprocessable()->assertJsonPath('code', EventCaptureWindow::CODE);
        $this->assertSame(2, Media::where('event_id', $source->id)->count());
    }

    public function test_it_is_not_retroactive(): void
    {
        $event = $this->event(null);
        $early = $this->direct($this->guest, $event, '2026-11-20T12:00:00')->assertCreated()->json('data.ulid');

        $this->actingAs($this->admin)->patchJson('/api/admin/events/'.$event->ulid, ['capture_window_hours' => 3])->assertOk();
        $this->patchJson('/api/admin/events/'.$event->ulid, ['starts_at' => '2026-12-06T17:00:00Z'])->assertOk();

        $kept = Media::query()->where('ulid', $early)->sole();
        $this->assertSame($event->id, $kept->event_id);
        $this->assertSame(MediaPurpose::Event, $kept->purpose);
        $this->assertFalse($kept->trashed());
        $this->direct($this->guest, $event, '2026-11-20T12:00:00', 'again.jpg')->assertUnprocessable();
    }
}
