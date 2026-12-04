<?php

use App\Console\Commands\QueueHealthCommand;
use App\Models\MailDelivery;
use App\Services\Auth\InviteLineage;
use App\Services\Auth\SignIn;
use App\Services\Location\PlaceImportRuns;
use App\Services\SettingsService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sweep abandoned (never-completed) uploads hourly.
Schedule::command('media:prune-orphans')->hourly();
// Read back worker-derived hashes (PDQ, HLS content id and perceptual matches)
// for finished uploads, so near-duplicates are flagged even if nobody opens them.
Schedule::command('media:resolve-derived')->everyFiveMinutes()->withoutOverlapping();
// Mark rejected videos for the transcoder to skip (and its cleanup to reclaim).
Schedule::command('media:exclude-rejected')->everyFiveMinutes()->withoutOverlapping();
// Publish frames the transcoder's frame worker has written for new moments.
Schedule::command('media:sync-moment-frames')->everyMinute()->withoutOverlapping();

// When enabled, copy videos awaiting review for transcoding before approval.
Schedule::command('media:prepare-videos-for-review')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => app(SettingsService::class)->preReviewVideoProcessing());

// Email delivery records are operational evidence, not history: keep 90 days.
Schedule::command('model:prune', ['--model' => [MailDelivery::class]])->daily();

// The heartbeat is external evidence that cPanel is actually invoking
// schedule:run; a schedule definition by itself cannot prove that.
Schedule::call(fn () => Cache::forever(QueueHealthCommand::HEARTBEAT_KEY, now()->toIso8601String()))
    ->name('operations:scheduler-heartbeat')
    ->everyMinute();

// Shared hosting has no daemon manager. Drain the database queue for at most
// one cron tick, prioritizing chat wakeups while durable messages remain HTTP/
// database-backed. The two-minute lock expiry recovers quickly after a kill.
Schedule::command('queue:work database --queue=chat-notifications,default --stop-when-empty --max-time=50 --timeout=45 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(2);

// Under provider sign-in, apply people the identity provider deleted. Its lease
// keeps runs from overlapping; a run with a backlog is paced and takes minutes.
Schedule::command('bherila-auth:consume-identity-tombstones')
    ->everyFiveMinutes()
    ->runInBackground()
    ->when(fn (): bool => SignIn::usesProvider());

// Under the provider's invite rules, link accounts to their inviters from its
// admissions (docs/provider-invites.md).
Schedule::command('vora:sync-invite-lineage')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => InviteLineage::enabled());

// Keep replay storage bounded even after delegated access is switched off.
// This is a host command; it must not enter the embedded provider context.
Schedule::command('bherila-auth:prune-delegated-nonces')->daily()->withoutOverlapping();

// GeoNames city list: run imports requested from Admin → City list, and the
// optional monthly refresh, which queues one only when nothing is pending or
// running. The list is data, not code; `places:import` can also be run by hand
// at any time, and waits its turn through the same import lock.
Schedule::command('places:run-requested')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->when(fn (): bool => app(PlaceImportRuns::class)->hasPending());
Schedule::call(fn () => app(PlaceImportRuns::class)->queueScheduledRefresh())
    ->name('places:monthly-refresh')
    ->monthlyOn(3, '04:17')
    ->when(fn (): bool => app(PlaceImportRuns::class)->autoRefresh());
Schedule::call(fn () => app(PlaceImportRuns::class)->cleanup())
    ->name('places:cleanup')
    ->hourly();
