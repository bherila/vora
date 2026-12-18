<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_invitations', function (Blueprint $table): void {
            // When vora last asked the provider for this invitation's status
            // (vora:refresh-invitation-statuses); the least recently asked go first.
            $table->timestamp('status_checked_at')->nullable();
            $table->index(['status', 'status_checked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('provider_invitations', function (Blueprint $table): void {
            $table->dropIndex(['status', 'status_checked_at']);
            $table->dropColumn('status_checked_at');
        });
    }
};
