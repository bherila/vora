<?php

namespace Tests\Feature\Auth;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\EmbeddedAuthTestCase;

class RememberedLoginIndexScopeTest extends EmbeddedAuthTestCase
{
    public function test_fresh_host_and_embedded_realms_keep_independent_unique_remembered_logins(): void
    {
        $row = [
            'guard' => 'synthetic-guard', 'user_id' => '42', 'provider' => 'example',
            'subject' => 'ExampleSubject', 'generation' => 1,
            'token_hash' => str_repeat('a', 64), 'recorded_at' => now(),
        ];
        foreach (['provider_remembered_logins', 'auth_manager_provider_remembered_logins'] as $table) {
            DB::table($table)->insert($row);
            $indexes = collect(Schema::getIndexes($table));
            $this->assertTrue($indexes->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['guard', 'user_id']));
            try {
                DB::table($table)->insert($row);
                $this->fail('A duplicate remembered login must violate uniqueness.');
            } catch (QueryException $exception) {
                $this->assertTrue(in_array((string) $exception->getCode(), ['23000', '19'], true));
            }
            DB::table($table)->insert([...$row, 'guard' => 'another-guard']);
            $this->assertSame(2, DB::table($table)->count());
        }
    }

    public function test_existing_sqlite_host_index_is_renamed_idempotently_without_changing_rows(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite indexes have a database-wide namespace.');
        }
        // The fresh fixture already migrated both realms. Recreate the old host index
        // name after removing the provider index to model an upgrade from 0.1.8.
        // Since provider 0.1.28 the provider index names are prefixed in embedded
        // databases, so drop whichever name the fixture's migration gave it.
        $providerIndex = collect(Schema::getIndexes('auth_manager_provider_remembered_logins'))
            ->first(fn (array $index): bool => $index['unique'] && $index['columns'] === ['guard', 'user_id']);
        $this->assertNotNull($providerIndex);
        Schema::table('auth_manager_provider_remembered_logins', static function (Blueprint $table) use ($providerIndex): void {
            $table->dropUnique($providerIndex['name']);
        });
        Schema::table('provider_remembered_logins', static function (Blueprint $table): void {
            $table->renameIndex('vora_provider_remembered_logins_guard_user', 'provider_remembered_logins_guard_user');
        });
        DB::table('provider_remembered_logins')->insert([
            'guard' => 'existing-guard', 'user_id' => '42', 'provider' => 'example',
            'subject' => 'ExistingSubject', 'generation' => 1, 'epoch' => 2,
            'token_hash' => str_repeat('b', 64), 'recorded_at' => '2026-11-20 12:00:00',
        ]);
        $before = (array) DB::table('provider_remembered_logins')->sole();
        $migration = require database_path('migrations/2026_11_29_000000_scope_host_remembered_login_index.php');
        $migration->up();
        $migration->up();

        $this->assertSame($before, (array) DB::table('provider_remembered_logins')->sole());
        $this->assertTrue(Schema::hasIndex('provider_remembered_logins', 'vora_provider_remembered_logins_guard_user', 'unique'));
        $this->assertFalse(Schema::hasIndex('provider_remembered_logins', 'provider_remembered_logins_guard_user'));
        Schema::table('auth_manager_provider_remembered_logins', static function (Blueprint $table): void {
            $table->unique(['guard', 'user_id'], 'provider_remembered_logins_guard_user');
        });
    }
}
