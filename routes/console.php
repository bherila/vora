<?php

use App\Console\Commands\QueueHealthCommand;
use App\Models\InviteLink;
use App\Models\MailDelivery;
use App\Models\ProviderInvitation;
use App\Services\Auth\InviteLineage;
use App\Services\Events\GuestLinks;
use App\Services\Location\PlaceImportRuns;
use App\Support\InstanceFeatures;
use App\Support\LogRetention;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sweep abandoned (never-completed) uploads hourly.
Schedule::command('media:retry-object-deletes')->everyMinute()->withoutOverlapping();
Schedule::command('media:consolidate-approved --apply --limit=30')->hourly()
    ->when(fn (): bool => (bool) config('media.consolidate_approved'))->withoutOverlapping();
Schedule::command('media:prune-orphans')->hourly();
Schedule::command('media:prune-access-logs')->dailyAt('03:17')->withoutOverlapping();
Schedule::command('accounts:prune-logs')->dailyAt('03:22')->withoutOverlapping();
// The package commands cannot leave out one account's rows, so a legal hold pauses them for everyone.
foreach (['bherila-auth:prune-audit-log' => '03:27', 'bherila-auth:anonymize-audit-log' => '03:32'] as $command => $time) {
    Schedule::command($command)->dailyAt($time)
        ->when(fn (): bool => LogRetention::heldAccounts()->doesntExist())->withoutOverlapping();
}
// Read back worker-derived hashes (PDQ, HLS content id and perceptual matches)
// for finished uploads, so near-duplicates are flagged even if nobody opens them.
Schedule::command('media:resolve-derived')->everyFiveMinutes()->withoutOverlapping();
// What Admin → Media processing shows of the video workers while nobody has it open.
Schedule::command('media:read-video-worker-records')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('media:group-photo-versions --limit=20')->everyMinute()->withoutOverlapping();
Schedule::command('media:deduplicate-originals --limit=20')->everyFiveMinutes()
    ->when(fn (): bool => (bool) config('media.deduplicate_originals'))->withoutOverlapping();
// Copy new uploads to the backup bucket, and alert when that has not worked
// (docs/media/backup.md). Neither a long run nor a slow alert holds up the rest.
Schedule::command('media:backup')->hourlyAt(17)->runInBackground()
    ->when(fn (): bool => (bool) config('media.backup.enabled'));
Schedule::command('media:backup-check')->hourlyAt(52)->runInBackground()
    ->when(fn (): bool => (bool) config('media.backup.enabled'));
// Mark rejected videos for the transcoder to skip (and its cleanup to reclaim).
Schedule::command('media:exclude-rejected')->everyFiveMinutes()->withoutOverlapping();
// Publish frames the transcoder's frame worker has written for new moments.
Schedule::command('media:sync-moment-frames')->everyMinute()->withoutOverlapping();

// Fallback for the job queued when a video upload completes: copy videos
// awaiting review into reviewed storage, which review and transcoding use.
Schedule::command('media:prepare-videos-for-review')
    ->everyMinute()
    ->withoutOverlapping();

// Opt-in reminders for interrupted uploads: a suspended page cannot run a
// timer, so the scheduler sends them. Each batch is claimed once, so a run
// that overlaps or repeats sends nothing twice.
Schedule::command('uploads:send-reminders')->everyMinute()->withoutOverlapping(5);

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

// Apply people the identity provider deleted. Its lease keeps runs from
// overlapping; a run with a backlog is paced and takes minutes.
Schedule::command('bherila-auth:consume-identity-tombstones')
    ->everyFiveMinutes()
    ->runInBackground();

// Follow people whose accounts the identity provider merged. Someone with an account
// under both identities keeps both until an IdentityMergeHandler says how to combine them.
Schedule::command('bherila-auth:consume-identity-merges')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground();

// Under the provider's invite rules, link accounts to their inviters from its
// admissions (docs/provider-invites.md).
Schedule::command('vora:sync-invite-lineage')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => InviteLineage::enabled());

// Add people who used an Event's guest link while the provider could not be read,
// or before their account could join. Every minute: guests are waiting for it.
Schedule::command('events:sync-guest-links')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->when(fn (): bool => InstanceFeatures::enabled('events')
        && app(GuestLinks::class)->hasWork());

// Record which provider invitations were accepted or revoked, so the Invites
// page does not show an accepted invitation as expired, and act on any that make
// their recipient an administrator. Nothing to ask about unless invitations were
// sent through the provider.
Schedule::command('vora:refresh-invitation-statuses')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->when(fn (): bool => ProviderInvitation::query()->where('status', ProviderInvitation::PENDING)->exists()
        || ProviderInvitation::query()->awaitingAdministrator()->exists()
        || InviteLink::query()->activeInviteLinks()->exists());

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
