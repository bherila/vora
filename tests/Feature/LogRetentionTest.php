<?php

namespace Tests\Feature;

use App\Enums\Audience;
use App\Models\BlockAuditLog;
use App\Models\FollowRequestAuditLog;
use App\Models\Media;
use App\Models\MediaAccessEvent;
use App\Models\MediaPlaybackAuditLog;
use App\Models\PrivacyAuditLog;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use App\Services\Moderation\AccountModeration;
use App\Support\LogRetention;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class LogRetentionTest extends TestCase
{
    use RefreshDatabase;

    private const array AUTH_CLEANUP = ['bherila-auth:anonymize-audit-log', 'bherila-auth:prune-audit-log'];

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $attributes
     */
    private function aged(string $model, int $days, array $attributes): Model
    {
        $row = (new $model)->forceFill($attributes + ['created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days)]);
        $row->save();

        return $row->refresh();
    }

    private function privacyChange(int $days, ?User $by): Model
    {
        return $this->aged(PrivacyAuditLog::class, $days, [
            'privacyable_type' => 'media', 'privacyable_id' => 1, 'user_id' => $by?->id, 'action' => PrivacyAuditLog::ACTION_UPDATED,
            'new_audience' => Audience::Everyone->value, 'new_discoverable' => true, 'ip_address' => '192.0.2.1', 'user_agent' => 'Browser',
        ]);
    }

    private function held(): User
    {
        return User::factory()->approved()->create(['legal_hold_at' => now()]);
    }

    /** @return array<string, array{mixed, int|null}> */
    public static function settings(): array
    {
        return [
            'integer' => [30, 30], 'env string' => ['365', 365], 'unset' => [null, null], 'blank' => ['', null],
            'zero' => ['0', null], 'negative' => [-5, null], 'fraction' => ['1.5', null], 'words' => ['30 days', null], 'true' => [true, null],
        ];
    }

    #[DataProvider('settings')]
    public function test_only_a_positive_whole_number_is_a_retention(mixed $setting, ?int $days): void
    {
        $this->assertSame($days, LogRetention::days($setting));
    }

    public function test_the_defaults_are_a_year_for_history_and_ninety_days_for_network_details(): void
    {
        $this->assertSame(365, config('bherila-auth.audit.retention_days'));
        $this->assertSame(90, config('bherila-auth.audit.anonymize_after_days'));
        $this->assertSame(['retention_days' => 365, 'network_retention_days' => 90], config('logging.account_history'));
        $this->assertSame(['retention_days' => 90, 'playback_audit_retention_days' => 90], config('media.access_log'));
    }

    public function test_account_history_loses_network_details_and_is_then_deleted(): void
    {
        $person = User::factory()->approved()->create();
        $expired = [
            $this->privacyChange(366, $person),
            $this->privacyChange(366, null),
            $this->aged(BlockAuditLog::class, 366, ['actor_id' => $person->id, 'blocker_id' => $person->id, 'action' => BlockAuditLog::ACTION_BLOCKED]),
            $this->aged(FollowRequestAuditLog::class, 366, ['actor_id' => $person->id, 'requester_id' => $person->id, 'action' => 'requested']),
        ];
        $aged = $this->privacyChange(91, $person);
        $recent = $this->privacyChange(89, $person);
        $block = $this->aged(BlockAuditLog::class, 364, ['actor_id' => $person->id, 'blocker_id' => $person->id, 'action' => BlockAuditLog::ACTION_BLOCKED]);

        $this->artisan('accounts:prune-logs', ['--dry-run' => true])
            ->expectsOutput('Would delete 2 privacy changes older than 365 days.')->assertSuccessful();
        $this->assertSame('192.0.2.1', $aged->fresh()?->getAttribute('ip_address'));

        $this->artisan('accounts:prune-logs')->assertSuccessful();

        array_map($this->assertModelMissing(...), $expired);
        $this->assertModelExists($block);
        $this->assertSame(['ip_address' => null, 'user_agent' => null] + $aged->getRawOriginal(), $this->sorted($aged));
        $this->assertSame($recent->getRawOriginal(), $recent->fresh()?->getRawOriginal());
    }

    /** @return array<string, mixed> the stored row, cleared columns first */
    private function sorted(Model $row): array
    {
        $stored = $row->fresh()?->getRawOriginal() ?? [];

        return ['ip_address' => $stored['ip_address'], 'user_agent' => $stored['user_agent']] + $stored;
    }

    public function test_records_naming_an_account_under_a_legal_hold_are_kept_whole(): void
    {
        $held = $this->held();
        $other = User::factory()->approved()->create();
        $media = Media::factory()->for($other)->approved()->create();
        $kept = [
            $this->privacyChange(4000, $held),
            $this->aged(BlockAuditLog::class, 4000, ['actor_id' => $other->id, 'blocker_id' => $other->id, 'blocked_user_id' => $held->id, 'action' => BlockAuditLog::ACTION_BLOCKED]),
            $this->aged(FollowRequestAuditLog::class, 4000, ['actor_id' => $other->id, 'requester_id' => $other->id, 'recipient_id' => $held->id, 'action' => 'requested']),
            $this->aged(MediaPlaybackAuditLog::class, 4000, ['media_id' => $media->id, 'user_id' => $held->id, 'action' => 'hls_manifest', 'path' => 'master.m3u8', 'ip_address' => '192.0.2.1']),
        ];
        $free = $this->aged(MediaPlaybackAuditLog::class, 4000, ['media_id' => $media->id, 'user_id' => $other->id, 'action' => 'hls_manifest', 'path' => 'master.m3u8']);
        $deletedAccounts = $this->privacyChange(4000, null);
        // A held account that was since soft-deleted still counts.
        $held->delete();

        $this->artisan('accounts:prune-logs')->assertSuccessful();
        $this->artisan('media:prune-access-logs')->assertSuccessful();

        foreach ($kept as $row) {
            $this->assertSame($row->getRawOriginal(), $row->fresh()?->getRawOriginal());
        }
        $this->assertModelMissing($free);
        $this->assertModelMissing($deletedAccounts);
    }

    public function test_a_blank_setting_keeps_every_record(): void
    {
        config([
            'media.access_log' => ['retention_days' => '', 'playback_audit_retention_days' => '0'],
            'logging.account_history' => ['retention_days' => '', 'network_retention_days' => '0'],
        ]);
        $person = User::factory()->approved()->create();
        $media = Media::factory()->for($person)->approved()->create();
        $change = $this->privacyChange(4000, $person);
        $view = $this->aged(MediaAccessEvent::class, 4000, ['media_id' => $media->id, 'user_id' => $person->id, 'kind' => 'view', 'day' => '2020-01-01']);
        $play = $this->aged(MediaPlaybackAuditLog::class, 4000, ['media_id' => $media->id, 'user_id' => $person->id, 'action' => 'hls_manifest', 'path' => 'master.m3u8']);

        $this->artisan('media:prune-access-logs')->assertSuccessful();
        $this->artisan('accounts:prune-logs')->assertSuccessful();

        $this->assertModelExists($view);
        $this->assertModelExists($play);
        $this->assertSame('192.0.2.1', $change->fresh()?->getAttribute('ip_address'));
        $this->actingAs(User::factory()->admin()->create())->getJson("/api/admin/media/{$media->ulid}/access")
            ->assertOk()->assertJsonPath('retention_days', null)->assertJsonCount(1, 'data');
    }

    public function test_sign_in_activity_is_pruned_daily_unless_an_account_is_held(): void
    {
        $prune = collect(app(Schedule::class)->events())
            ->sole(fn (Event $event): bool => str_contains((string) $event->command, 'bherila-auth:prune-audit-log'));
        $this->assertTrue($prune->filtersPass($this->app));
        $old = $this->aged(AuthAuditLog::class, 366, ['event' => 'login_succeeded', 'succeeded' => true]);
        $recent = $this->aged(AuthAuditLog::class, 364, ['event' => 'login_succeeded', 'succeeded' => true]);

        $this->artisan('bherila-auth:prune-audit-log')->assertSuccessful();
        $this->assertModelMissing($old);
        $this->assertModelExists($recent);

        $this->held()->delete();
        $this->assertFalse($prune->filtersPass($this->app));
    }

    public function test_sign_in_activity_loses_personal_details_daily_unless_an_account_is_held(): void
    {
        $anonymize = collect(app(Schedule::class)->events())
            ->sole(fn (Event $event): bool => str_contains((string) $event->command, 'bherila-auth:anonymize-audit-log'));
        $this->assertTrue($anonymize->filtersPass($this->app));
        $details = ['email' => 'person@example.test', 'ip_address' => '192.0.2.1', 'user_agent' => 'Browser', 'session_id' => 'session'];
        $event = ['event' => 'login_succeeded', 'succeeded' => true];
        $old = $this->aged(AuthAuditLog::class, 91, $event + $details);
        $recent = $this->aged(AuthAuditLog::class, 89, $event + $details);

        $this->artisan('bherila-auth:anonymize-audit-log')->assertSuccessful();
        $this->assertSame(array_fill_keys(array_keys($details), null) + $event, $old->fresh()?->only([...array_keys($details), ...array_keys($event)]));
        $this->assertSame($details, $recent->fresh()?->only(array_keys($details)));

        $this->held()->delete();
        $this->assertFalse($anonymize->filtersPass($this->app));
    }

    public function test_a_hold_placed_after_scheduling_stops_both_sign_in_commands_at_execution(): void
    {
        foreach (self::AUTH_CLEANUP as $command) {
            $event = collect(app(Schedule::class)->events())
                ->sole(fn (Event $event): bool => str_contains((string) $event->command, $command));
            $this->assertTrue($event->filtersPass($this->app));
        }

        $row = $this->aged(AuthAuditLog::class, 366, ['event' => 'login_succeeded', 'succeeded' => true, 'email' => 'person@example.test']);
        $person = User::factory()->approved()->create();
        $moderation = app(AccountModeration::class);
        $moderation->placeLegalHold($person, User::factory()->admin()->create(), null);
        $person->delete();

        foreach (self::AUTH_CLEANUP as $command) {
            $this->artisan($command)->assertSuccessful();
            $this->assertSame('person@example.test', $row->fresh()?->getAttribute('email'));
        }

        $moderation->releaseLegalHold($person);
        $this->artisan('bherila-auth:anonymize-audit-log')->assertSuccessful();
        $this->assertModelExists($row);
        $this->assertNull($row->fresh()?->getAttribute('email'));
        $this->artisan('bherila-auth:prune-audit-log')->assertSuccessful();
        $this->assertModelMissing($row);
    }

    private function mariaDbConnection(string $name): Connection
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('The isolated MariaDB CI job exercises row locks and repeatable reads.');
        }

        $config = $connection->getConfig();
        unset($config['url']);
        $config['name'] = $name;
        $config['database'] = $connection->getDatabaseName();

        return DB::build($config);
    }

    public function test_cleanup_inside_an_old_snapshot_sees_a_newly_committed_hold(): void
    {
        // Use two independent sessions so the reader can roll back before the writer
        // removes its committed fixture. RefreshDatabase owns the default connection.
        $reader = $this->mariaDbConnection('audit_reader');
        $writer = $this->mariaDbConnection('hold_writer');
        $id = null;
        try {
            DB::usingConnection($writer->getName(), fn () => $this->assertDatabaseIsSafe());
            DB::usingConnection($reader->getName(), function () use ($reader, $writer, &$id): void {
                $this->assertDatabaseIsSafe();
                $reader->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $reader->beginTransaction();
                $this->assertFalse(LogRetention::heldAccounts()->exists());
                $row = $this->aged(AuthAuditLog::class, 366, ['event' => 'login_succeeded', 'succeeded' => true, 'email' => 'person@example.test']);

                $id = User::factory()->connection($writer->getName())->onLegalHold()->create()->id;
                $this->assertFalse(LogRetention::heldAccounts()->exists(), 'The ordinary read still uses the old snapshot.');

                foreach (self::AUTH_CLEANUP as $command) {
                    $this->assertSame(0, Artisan::call($command));
                    $this->assertSame('person@example.test', $row->fresh()?->getAttribute('email'));
                }
            });
        } finally {
            $reader->rollBack();
            if ($id !== null) {
                $writer->table('users')->where('id', $id)->delete();
            }
            DB::purge($writer->getName());
            DB::purge($reader->getName());
        }
    }

    public function test_no_cleanup_can_pass_an_uncommitted_hold_in_mariadb(): void
    {
        $other = $this->mariaDbConnection('audit_cleanup');
        // RefreshDatabase keeps the hold uncommitted. A plain existence check cannot see it.
        app(AccountModeration::class)->placeLegalHold(User::factory()->create(), User::factory()->admin()->create(), null);
        try {
            $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::usingConnection($other->getName(), function (): void {
                $this->assertDatabaseIsSafe();
                foreach ([...self::AUTH_CLEANUP, 'accounts:prune-logs', 'media:prune-access-logs'] as $command) {
                    try {
                        Artisan::call($command);
                        $this->fail("{$command} passed an uncommitted hold.");
                    } catch (QueryException $error) {
                        $this->assertSame(1205, $error->errorInfo[1]);
                        $this->assertStringContainsString('settings', $error->getSql());
                    }
                }
            });
        } finally {
            DB::purge($other->getName());
        }
    }

    public function test_deleting_an_account_clears_its_details_from_sign_in_and_admin_activity(): void
    {
        $admin = User::factory()->admin()->create();
        $person = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $event = ['event' => 'login_succeeded', 'succeeded' => true, 'ip_address' => '192.0.2.1', 'user_agent' => 'Browser', 'session_id' => 'session'];
        $signIn = $this->aged(AuthAuditLog::class, 1, $event + ['user_id' => $person->id, 'email' => $person->email]);
        $failed = $this->aged(AuthAuditLog::class, 1, ['succeeded' => false, 'user_id' => null, 'email' => $person->email] + $event);
        $byAdmin = $this->aged(AuthAuditLog::class, 1, $event + ['user_id' => $person->id, 'acting_user_id' => $admin->id, 'email' => $person->email]);
        $others = $this->aged(AuthAuditLog::class, 1, $event + ['user_id' => $other->id, 'email' => $other->email]);

        $this->actingAs($admin)->deleteJson("/api/admin/users/{$person->id}")->assertOk();

        $kept = ['user_id', 'email', 'ip_address', 'user_agent', 'session_id'];
        foreach ([$signIn, $failed] as $row) {
            $this->assertSame(array_fill_keys($kept, null), $row->fresh()?->only($kept));
        }
        $this->assertSame([null, '192.0.2.1'], [$byAdmin->fresh()?->getAttribute('email'), $byAdmin->fresh()?->getAttribute('ip_address')]);
        $this->assertSame($others->only($kept), $others->fresh()?->only($kept));
        $this->assertDatabaseMissing('auth_audit_log', ['email' => $person->email]);
    }

    public function test_deleting_an_account_clears_its_network_details_from_kept_history(): void
    {
        $admin = User::factory()->admin()->create();
        $person = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $media = Media::factory()->for($other)->approved()->create();
        $theirs = $this->privacyChange(1, $person);
        $play = $this->aged(MediaPlaybackAuditLog::class, 1, ['media_id' => $media->id, 'user_id' => $person->id, 'action' => 'hls_manifest', 'path' => 'master.m3u8', 'ip_address' => '192.0.2.1', 'user_agent' => 'Browser']);
        $notTheirs = $this->privacyChange(1, $other);

        $this->actingAs($admin)->deleteJson("/api/admin/users/{$person->id}")->assertOk();

        foreach ([$theirs, $play] as $row) {
            $this->assertSame(['user_id' => null, 'ip_address' => null, 'user_agent' => null], $row->fresh()?->only('user_id', 'ip_address', 'user_agent'));
        }
        $this->assertSame('192.0.2.1', $notTheirs->fresh()?->getAttribute('ip_address'));
    }

    public function test_an_account_is_not_deleted_when_the_deletion_cannot_be_recorded(): void
    {
        $admin = User::factory()->admin()->create();
        $person = User::factory()->approved()->create();
        AuthAuditLog::creating(static fn (AuthAuditLog $row) => $row->event === AdminActivityLog::ACCOUNT_PURGED
            ? throw new RuntimeException('Audit table unavailable.') : null);

        $this->actingAs($admin)->deleteJson("/api/admin/users/{$person->id}")->assertServerError();

        $this->assertModelExists($person);
        $this->assertDatabaseCount('refused_sign_ins', 0);
    }
}
