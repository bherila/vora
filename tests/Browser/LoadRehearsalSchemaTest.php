<?php

namespace Tests\Browser;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Builds the empty database for the local load rehearsal
 * (docs/wedding-readiness.md, scripts/load-rehearsal/localTarget.mjs).
 *
 * The migrations run where every test runs them, in this process's SQLite
 * :memory: database behind SafeTestCase's guard. The finished, account-free
 * result is then copied to one new file in the rehearsal's own temporary
 * directory, because several PHP processes cannot share a :memory: database.
 * No configured database is opened or migrated. Like the other files here it
 * is outside the default PHPUnit suites.
 */
class LoadRehearsalSchemaTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> VACUUM cannot run inside the usual test transaction. */
    protected array $connectionsToTransact = [];

    public function test_it_copies_an_empty_migrated_database_to_a_new_file(): void
    {
        $root = getenv('VORA_REHEARSAL_ROOT');
        if (! is_string($root) || $root === '') {
            $this->markTestSkipped('Started only by the local load rehearsal.');
        }

        $this->assertDatabaseIsSafe();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertFileExists($root.'/.vora-load-rehearsal', 'The directory was not made by the rehearsal.');
        $file = $root.'/database.sqlite';
        $this->assertFileDoesNotExist($file, 'The rehearsal never replaces a database.');
        $this->assertSame(0, DB::table('users')->count());

        DB::statement('VACUUM INTO ?', [$file]);

        $this->assertFileExists($file);
    }
}
