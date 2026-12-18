<?php

namespace Tests\Feature\Uploads;

use App\Enums\UploadReminderState;
use App\Models\PushSubscription;
use App\Models\UploadReminder;
use App\Models\User;
use App\Notifications\UploadInterruptedReminder;
use App\Notifications\UploadReminderDevice;
use App\Services\FileStorageService;
use App\Services\Uploads\UploadReminderDispatcher;
use App\Services\Uploads\UploadReminders;
use App\Support\RateLimits;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use NotificationChannels\WebPush\WebPushChannel;
use Tests\TestCase;

/**
 * Opt-in reminders for interrupted uploads (docs/media/upload-draft-review.md):
 * the per-device choice, the page's coalesced report, and the scheduler's
 * single, rechecked push. The clock is frozen and moved by hand; the push
 * channel is faked.
 */
class UploadReminderTest extends TestCase
{
    use RefreshDatabase;

    private const P256DH = 'BBERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERERE';

    private const AUTH = 'MzMzMzMzMzMzMzMzMzMzMw';

    private const PHONE = 'https://fcm.googleapis.com/fcm/send/phone';

    private const LAPTOP = 'https://fcm.googleapis.com/fcm/send/laptop';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->admin()->create(['id' => 100]);
        $this->freezeTime();
        Notification::fake();
        Queue::fake();
    }

    private function account(): User
    {
        return User::factory()->approved()->create();
    }

    private function device(User $user, string $endpoint = self::PHONE, bool $optIn = true): PushSubscription
    {
        $subscription = $user->updatePushSubscription($endpoint, self::P256DH, self::AUTH, 'aes128gcm');
        if ($optIn) {
            $this->actingAs($user)->putJson('/api/uploads/reminders', ['endpoint' => $endpoint, 'enabled' => true])
                ->assertOk()->assertJsonPath('data.enabled', true);
        }

        return PushSubscription::query()->findOrFail($subscription->id);
    }

    /** @param  array<string, mixed>  $report */
    private function signal(User $user, string $batch, array $report = []): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/uploads/batches/{$batch}/reminder", [
            'endpoint' => self::PHONE, 'state' => 'active', 'remaining' => 3, 'progress' => 0, 'seq' => ++$this->seq,
            ...$report,
        ]);
    }

    private function sendDue(): void
    {
        $this->artisan('uploads:send-reminders')->assertSuccessful();
    }

    private function assertRemindedOnce(PushSubscription $device): void
    {
        Notification::assertSentTo(new UploadReminderDevice($device), UploadInterruptedReminder::class);
        Notification::assertSentTimes(UploadInterruptedReminder::class, 1);
    }

    public function test_opting_in_is_per_device_reversible_and_only_for_the_callers_own_subscription(): void
    {
        $owner = $this->account();
        $other = $this->account();
        $this->device($owner, self::PHONE, optIn: false);
        $this->device($owner, self::LAPTOP, optIn: false);
        $this->device($other, 'https://fcm.googleapis.com/fcm/send/other', optIn: false);

        config(['webpush.vapid.public_key' => 'test-public-key']);
        $this->actingAs($owner)->getJson('/api/uploads/reminders')->assertOk()
            ->assertJsonPath('data.public_key', 'test-public-key')->assertJsonPath('data.endpoint_registered', false)
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.delay_minutes', 10);
        $this->actingAs($owner)->getJson('/api/uploads/reminders?endpoint='.urlencode(self::PHONE))
            ->assertOk()->assertJsonPath('data.endpoint_registered', true)->assertJsonPath('data.enabled', false);
        $this->actingAs($owner)->putJson('/api/uploads/reminders', ['endpoint' => self::PHONE, 'enabled' => true])
            ->assertOk()->assertJsonPath('data.enabled', true);
        $this->assertNotNull(PushSubscription::query()->where('endpoint', self::PHONE)->value('upload_reminders_at'));
        $this->assertNull(PushSubscription::query()->where('endpoint', self::LAPTOP)->value('upload_reminders_at'));

        // Another account's device, or none at all, is never matched.
        $this->actingAs($owner)->putJson('/api/uploads/reminders', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/other', 'enabled' => true])->assertNotFound();
        $this->actingAs($owner)->getJson('/api/uploads/reminders?endpoint='.urlencode('https://fcm.googleapis.com/fcm/send/other'))
            ->assertOk()->assertJsonPath('data.endpoint_registered', false)->assertJsonPath('data.enabled', false);

        $batch = (string) Str::uuid();
        $this->signal($owner, $batch)->assertOk()->assertJsonPath('data.tracking', true);
        $this->actingAs($owner)->putJson('/api/uploads/reminders', ['endpoint' => self::PHONE, 'enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertDatabaseCount('upload_reminders', 0);

        $this->travel(30)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();
    }

    public function test_nothing_is_tracked_or_sent_without_the_opt_in(): void
    {
        $owner = $this->account();
        $this->device($owner, optIn: false);

        $this->signal($owner, (string) Str::uuid())->assertOk()->assertJsonPath('data.tracking', false);
        $this->assertDatabaseCount('upload_reminders', 0);
        $this->travel(30)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();
    }

    public function test_a_healthy_slow_upload_is_never_reminded_while_progress_keeps_moving(): void
    {
        $owner = $this->account();
        $this->device($owner);
        $batch = (string) Str::uuid();

        $this->signal($owner, $batch, ['progress' => 0, 'remaining' => 1]);
        // One long video: a minute's worth of percent at a time for an hour.
        for ($minute = 1; $minute <= 60; $minute += 9) {
            $this->travel(9)->minutes();
            $this->signal($owner, $batch, ['progress' => $minute, 'remaining' => 1])->assertOk();
            $this->sendDue();
        }
        Notification::assertNothingSent();

        // Repeating the same progress is not progress.
        for ($i = 0; $i < 3; $i++) {
            $this->travel(4)->minutes();
            $this->signal($owner, $batch, ['progress' => 55, 'remaining' => 1]);
        }
        $this->sendDue();
        $this->assertRemindedOnce(PushSubscription::query()->firstOrFail());
    }

    public function test_a_stalled_direct_upload_gets_one_reminder_on_the_opted_in_device_only(): void
    {
        $owner = $this->account();
        $phone = $this->device($owner);
        $laptop = $this->device($owner, self::LAPTOP, optIn: false);
        $batch = (string) Str::uuid();
        $this->signal($owner, $batch, ['progress' => 120, 'remaining' => 4]);

        $this->travel(9)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();

        $this->travel(1)->minutes();
        $this->sendDue();
        $this->assertRemindedOnce($phone);
        Notification::assertNotSentTo(new UploadReminderDevice($laptop), UploadInterruptedReminder::class);
        Notification::assertNotSentTo($owner, UploadInterruptedReminder::class);

        // One per batch, however long it stays stalled.
        $this->travel(3)->hours();
        $this->sendDue();
        Notification::assertSentTimes(UploadInterruptedReminder::class, 1);
    }

    public function test_a_stalled_multipart_upload_counts_server_part_signatures_as_progress(): void
    {
        $owner = $this->account();
        $phone = $this->device($owner);
        $batch = (string) Str::uuid();
        $this->signal($owner, $batch, ['remaining' => 1]);

        // The page is suspended, but parts are still being signed (or a
        // worker is completing them): the server's own events keep it alive.
        $this->travel(8)->minutes();
        app(UploadReminders::class)->touch($owner->id, strtoupper($batch));
        $this->travel(8)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();

        $this->travel(2)->minutes();
        $this->sendDue();
        $this->assertRemindedOnce($phone);
    }

    public function test_background_completions_silence_the_reminder_even_when_the_page_stays_asleep(): void
    {
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('fileExists')->andReturn(true);
            $mock->shouldReceive('getFileSize')->andReturn(8);
        });
        $owner = $this->account();
        $this->device($owner);
        $batch = (string) Str::uuid();
        $this->signal($owner, $batch, ['remaining' => 2]);

        foreach (['first.jpg', 'second.jpg'] as $index => $name) {
            $id = $this->actingAs($owner)->postJson('/api/uploads', [
                'type' => 'photo', 'filename' => $name, 'content_type' => 'image/jpeg', 'size' => 8,
                'upload_batch' => $batch, 'destination' => ['kind' => 'profile'],
            ])->assertCreated()->json('data.id');
            $this->postJson('/api/media/'.$id.'/complete')->assertOk();
            // A worker retry after a lost response cannot count the same file twice.
            $this->postJson('/api/media/'.$id.'/complete')->assertOk();
            $this->assertSame(1 - $index, UploadReminder::query()->firstOrFail()->remaining);
        }

        $this->travel(15)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();
    }

    public function test_a_reserve_on_the_server_is_progress_and_discarding_the_batch_is_a_stop(): void
    {
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
        $owner = $this->account();
        $this->device($owner);
        $batch = (string) Str::uuid();
        $this->signal($owner, $batch);

        $this->travel(9)->minutes();
        $this->actingAs($owner)->postJson('/api/uploads', [
            'type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => $batch, 'destination' => ['kind' => 'profile'],
        ])->assertCreated();
        $this->travel(9)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();

        $this->actingAs($owner)->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => $batch])->assertOk();
        $this->assertSame(UploadReminderState::Stopped, UploadReminder::query()->firstOrFail()->state);
        $this->travel(1)->hours();
        $this->sendDue();
        Notification::assertNothingSent();
    }

    public function test_stop_pause_finish_and_kept_drafts_never_remind(): void
    {
        $owner = $this->account();
        $this->device($owner);
        $batches = [];
        foreach (['stopped', 'paused', 'finished'] as $state) {
            $batches[$state] = (string) Str::uuid();
            $this->signal($owner, $batches[$state]);
            $this->signal($owner, $batches[$state], ['state' => $state, 'remaining' => $state === 'finished' ? 0 : 2]);
        }
        // Everything uploaded and left as private drafts for later: the page
        // reports nothing left to send. The bell keeps those, not a push.
        $kept = (string) Str::uuid();
        $this->signal($owner, $kept, ['remaining' => 0, 'progress' => 500]);

        // A late report from before the stop cannot revive it.
        $this->actingAs($owner)->postJson("/api/uploads/batches/{$batches['stopped']}/reminder", [
            'endpoint' => self::PHONE, 'state' => 'active', 'remaining' => 2, 'progress' => 0, 'seq' => 1,
        ])->assertOk();

        $this->travel(30)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();
        $this->assertSame(UploadReminderState::Stopped, UploadReminder::query()->where('batch', $batches['stopped'])->value('state'));
    }

    public function test_completion_that_races_the_scheduler_wins_and_duplicate_runs_send_once(): void
    {
        $owner = $this->account();
        $phone = $this->device($owner);
        $dispatcher = app(UploadReminderDispatcher::class);
        $finishing = (string) Str::uuid();
        $this->signal($owner, $finishing);
        $this->travel(11)->minutes();

        // Selected as due, then the page reports the last file finished.
        $groups = $dispatcher->dueGroups();
        $this->assertSame([$phone->id], array_keys($groups));
        $this->signal($owner, $finishing, ['state' => 'finished', 'remaining' => 0, 'progress' => 300]);
        $this->assertFalse($dispatcher->remindDevice($phone->id, $groups[$phone->id]));
        Notification::assertNothingSent();

        // An interrupted Submit leaves only uploaded drafts: nothing to send.
        $stalled = (string) Str::uuid();
        $this->signal($owner, $stalled);
        $this->travel(11)->minutes();
        $groups = $dispatcher->dueGroups();
        // Two overlapping runs with the same selection, then a retry.
        $this->assertTrue($dispatcher->remindDevice($phone->id, $groups[$phone->id]));
        $this->assertFalse($dispatcher->remindDevice($phone->id, $groups[$phone->id]));
        $this->sendDue();
        $this->sendDue();
        $this->assertRemindedOnce($phone);
    }

    public function test_overlapping_batches_on_one_device_become_one_push_and_the_device_cools_down(): void
    {
        $owner = $this->account();
        $phone = $this->device($owner);
        $this->signal($owner, (string) Str::uuid());
        $this->signal($owner, (string) Str::uuid(), ['remaining' => 9]);
        $this->travel(10)->minutes();
        $this->sendDue();
        $this->assertRemindedOnce($phone);
        $this->assertSame(2, UploadReminder::query()->whereNotNull('reminded_at')->count());

        $this->signal($owner, (string) Str::uuid());
        $this->travel(15)->minutes();
        $this->sendDue();
        Notification::assertSentTimes(UploadInterruptedReminder::class, 1);
    }

    public function test_a_revoked_or_expired_subscription_ends_tracking(): void
    {
        $owner = $this->account();
        $this->device($owner);
        $this->signal($owner, (string) Str::uuid());

        // Turning off push for the device (or the push service reporting the
        // subscription gone, which deletes it) removes the choice and the rows.
        $this->actingAs($owner)->deleteJson('/api/push-subscriptions', ['endpoint' => self::PHONE])->assertOk();
        $this->assertDatabaseCount('upload_reminders', 0);
        $this->travel(30)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();

        // A report naming the gone device is not tracked.
        $this->signal($owner, (string) Str::uuid())->assertJsonPath('data.tracking', false);
        $this->assertDatabaseCount('upload_reminders', 0);
    }

    public function test_two_accounts_on_one_device_never_get_each_others_reminder(): void
    {
        $first = $this->account();
        $second = $this->account();
        $this->device($first);
        $batch = (string) Str::uuid();
        $this->signal($first, $batch);

        // The second account cannot report through the first one's device.
        $this->signal($second, (string) Str::uuid())->assertJsonPath('data.tracking', false);

        // The second account turns on notifications on the same browser: the
        // endpoint moves to it, and the first account's choice and rows go.
        $phone = $this->device($second);
        $this->assertDatabaseMissing('upload_reminders', ['user_id' => $first->id]);
        $this->travel(30)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();

        $this->signal($second, $batch)->assertJsonPath('data.tracking', true);
        $this->travel(10)->minutes();
        $this->sendDue();
        $this->assertRemindedOnce($phone);
        $this->assertSame($second->id, UploadReminder::query()->where('batch', $batch)->value('user_id'));
    }

    public function test_signing_out_or_another_session_ends_the_reminder(): void
    {
        $owner = $this->account();
        $phone = $this->device($owner);
        $reminders = app(UploadReminders::class);
        $sessionId = Str::random(40);
        $batch = (string) Str::uuid();
        $this->signal($owner, $batch);
        UploadReminder::query()->update(['session_key' => $reminders->sessionKey($sessionId)]);

        // With database sessions, the reporting session must still be this account's.
        config(['session.driver' => 'database']);
        $this->travel(10)->minutes();
        DB::table('sessions')->insert(['id' => $sessionId, 'user_id' => $this->account()->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        $this->sendDue();
        Notification::assertNothingSent();

        UploadReminder::query()->update(['reminded_at' => null]);
        DB::table('sessions')->where('id', $sessionId)->update(['user_id' => $owner->id]);
        $this->sendDue();
        $this->assertRemindedOnce($phone);

        // Signing out on the device forgets what its session reported.
        $other = (string) Str::uuid();
        $this->signal($owner, $other);
        UploadReminder::query()->where('batch', $other)->update(['session_key' => $reminders->sessionKey($sessionId)]);
        $session = $this->app['session']->driver('array');
        $session->setId($sessionId);
        request()->setLaravelSession($session);
        event(new Logout('web', $owner));
        $this->assertDatabaseMissing('upload_reminders', ['batch' => $other]);
    }

    public function test_the_push_names_nothing_and_logs_nothing_about_the_upload(): void
    {
        Log::spy();
        config(['app.name' => 'Vora']);
        $owner = $this->account();
        $phone = $this->device($owner);
        $batch = (string) Str::uuid();
        $this->signal($owner, $batch, ['remaining' => 7, 'progress' => 321]);
        $this->travel(10)->minutes();
        $this->artisan('uploads:send-reminders')->expectsOutputToContain('Sent 1 upload reminder')->assertSuccessful();

        Notification::assertSentTo(new UploadReminderDevice($phone), UploadInterruptedReminder::class, function (UploadInterruptedReminder $notification, array $channels) use ($phone, $batch, $owner): bool {
            $this->assertSame([WebPushChannel::class], $channels);
            $message = $notification->toWebPush(new UploadReminderDevice($phone), $notification)->toArray();
            $this->assertSame('Vora', $message['title']);
            $this->assertSame('Open Vora to continue your upload.', $message['body']);
            $this->assertSame(['url' => '/upload', 'type' => 'upload_reminder'], $message['data']);
            $json = json_encode($message, JSON_THROW_ON_ERROR);
            foreach ([$batch, self::PHONE, $owner->name, $owner->email, '7', '321'] as $secret) {
                $this->assertStringNotContainsString($secret, $json);
            }

            return true;
        });
        // No bell row: unread counts do not change.
        $this->assertSame(0, $owner->notifications()->count());
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('warning');

        // Only counts and timestamps are stored.
        $this->assertSame(
            ['id', 'user_id', 'push_subscription_id', 'batch', 'session_key', 'state', 'remaining', 'progress', 'seq', 'last_activity_at', 'reminded_at', 'expires_at', 'created_at', 'updated_at'],
            array_keys((array) DB::table('upload_reminders')->first()),
        );
    }

    public function test_tracking_rows_expire_and_are_bounded_per_account(): void
    {
        $owner = $this->account();
        $this->device($owner);
        for ($i = 0; $i < UploadReminders::MAX_TRACKED_PER_USER + 3; $i++) {
            $this->signal($owner, (string) Str::uuid())->assertOk();
        }
        $this->assertSame(UploadReminders::MAX_TRACKED_PER_USER, UploadReminder::query()->count());

        $this->travel(7)->hours();
        $this->artisan('uploads:send-reminders')->expectsOutputToContain('pruned '.UploadReminders::MAX_TRACKED_PER_USER)->assertSuccessful();
        $this->assertDatabaseCount('upload_reminders', 0);
    }

    public function test_reports_are_bounded_and_the_routes_have_their_own_limiters(): void
    {
        $owner = $this->account();
        $this->device($owner);
        $batch = (string) Str::uuid();
        foreach ([
            ['state' => 'uploading'], ['remaining' => -1], ['remaining' => 100_001], ['progress' => 10_000_001],
            ['seq' => 0], ['seq' => 9007199254740992], ['endpoint' => 'not a url'], ['endpoint' => 'https://example.com/'.str_repeat('a', 500)],
            ['remaining' => [1]],
        ] as $bad) {
            $this->signal($owner, $batch, $bad)->assertUnprocessable();
        }
        $this->actingAs($owner)->postJson('/api/uploads/batches/not-a-batch/reminder', [])->assertNotFound();
        $this->actingAs($owner)->putJson('/api/uploads/reminders', ['endpoint' => self::PHONE])->assertUnprocessable();
        $this->assertDatabaseCount('upload_reminders', 0);

        $expected = [
            ['PUT', 'api/uploads/reminders', 'throttle:upload-reminder-opt-in', 'upload-reminder-opt-in', RateLimits::UPLOAD_REMINDER_OPT_IN_PER_MINUTE],
            ['POST', 'api/uploads/batches/{batch}/reminder', 'throttle:upload-reminder-signal', 'upload-reminder-signal', RateLimits::UPLOAD_REMINDER_SIGNALS_PER_MINUTE],
        ];
        foreach ($expected as [$method, $uri, $throttle, $limiter, $perMinute]) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route): bool => $route->uri() === $uri && in_array($method, $route->methods(), true));
            $this->assertNotNull($route, "No {$method} {$uri} route.");
            $this->assertContains($throttle, $route->gatherMiddleware());

            $request = Request::create('/'.$uri, $method);
            $request->setUserResolver(fn (): User => (new User)->forceFill(['id' => 7]));
            $limit = RateLimiter::limiter($limiter)($request);
            $this->assertInstanceOf(Limit::class, $limit);
            $this->assertSame($perMinute, $limit->maxAttempts);
            $this->assertSame("{$limiter}:user:7", $limit->key);
        }
    }

    public function test_an_account_that_can_no_longer_sign_in_is_not_reminded(): void
    {
        $owner = $this->account();
        $this->device($owner);
        $this->signal($owner, (string) Str::uuid());
        $owner->forceFill(['is_disabled' => true])->save();
        $this->travel(10)->minutes();
        $this->sendDue();
        Notification::assertNothingSent();
    }
}
