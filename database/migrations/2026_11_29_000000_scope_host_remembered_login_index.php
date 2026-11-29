<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite indexes share a database namespace with the embedded provider.
        // Explicit names are not covered by Laravel's prefix_indexes setting.
        if (Schema::getConnection()->getDriverName() === 'sqlite'
            && Schema::hasTable('provider_remembered_logins')
            && Schema::hasIndex('provider_remembered_logins', 'provider_remembered_logins_guard_user')) {
            Schema::table('provider_remembered_logins', static function (Blueprint $table): void {
                $table->renameIndex('provider_remembered_logins_guard_user', 'vora_provider_remembered_logins_guard_user');
            });
        }
    }

    // Keep the namespace separation if an older application release is restored.
    public function down(): void {}
};
