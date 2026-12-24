<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Moderation\AccountModeration;
use BWH\Auth\Models\AuthAuditLog;
use BWH\AuthManager\Embedded\EmbeddedContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\EmbeddedAuthTestCase;

class EmbeddedAuditRetentionTest extends EmbeddedAuthTestCase
{
    private const string PRUNE = 'auth-manager:prune-audit-log';

    public function test_the_provider_log_is_pruned_daily_after_a_year_and_vora_log_is_left_alone(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($event): bool => is_string($event->command) && str_contains($event->command, self::PRUNE));
        $this->assertSame('0 0 * * *', $event->expression);
        $host = DB::getDefaultConnection();
        $this->signIn('host_old', 366);
        $this->inProvider(function (): void {
            $this->signIn('provider_old', 366);
            $this->signIn('provider_recent', 364);
        });

        $this->artisan(self::PRUNE)->assertSuccessful();

        $this->assertSame(['provider_recent'], $this->providerEvents());
        $this->assertSame(['host_old'], AuthAuditLog::query()->pluck('event')->all());
        $this->assertSame($host, DB::getDefaultConnection());
        $this->assertFalse(app(EmbeddedContext::class)->active());
    }

    public function test_a_legal_hold_on_a_vora_account_pauses_the_provider_log_cleanup(): void
    {
        $this->inProvider(function (): void {
            $this->signIn('provider_old', 366);
            $this->signIn('provider_recent', 1);
        });
        $person = User::factory()->approved()->create();
        $moderation = app(AccountModeration::class);
        $moderation->placeLegalHold($person, User::factory()->admin()->create(), null);
        $person->delete();

        $this->artisan(self::PRUNE)->expectsOutput('Auth audit cleanup paused for a legal hold.')->assertSuccessful();
        $this->assertSame(['provider_old', 'provider_recent'], $this->providerEvents());

        $moderation->releaseLegalHold($person);
        $this->artisan(self::PRUNE)->assertSuccessful();
        $this->assertSame(['provider_recent'], $this->providerEvents());
    }

    private function signIn(string $event, int $days): void
    {
        (new AuthAuditLog)->forceFill(['event' => $event, 'succeeded' => true, 'created_at' => now()->subDays($days)])->save();
    }

    /** @param  callable(): void  $work */
    private function inProvider(callable $work): void
    {
        app(EmbeddedContext::class)->run($work);
    }

    /** @return list<string> */
    private function providerEvents(): array
    {
        return app(EmbeddedContext::class)->run(
            static fn (): array => array_values(AuthAuditLog::query()->where('event', 'like', 'provider_%')->orderBy('id')->pluck('event')->all()),
        );
    }
}
