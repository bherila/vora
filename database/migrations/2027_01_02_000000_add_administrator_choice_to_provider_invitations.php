<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_invitations', function (Blueprint $table): void {
            // The administrator who last chose that whoever accepts becomes one here; null when
            // nobody has. Not always the inviter. App\Services\Auth\InvitedAdministrators.
            $table->foreignId('admin_requested_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            // Once decided, 'granted' or 'declined', and never decided again.
            $table->string('admin_outcome', 16)->nullable();
        });
        Schema::table('provider_invitations', function (Blueprint $table): void {
            // DATETIME, not TIMESTAMP: MariaDB without explicit_defaults_for_timestamp made this
            // column ON UPDATE CURRENT_TIMESTAMP, so changing the choice would expire the invitation.
            $table->dateTime('expires_at')->change();
        });
    }

    /** The expiry stays a DATETIME: the old type changed it on every update. */
    public function down(): void
    {
        Schema::table('provider_invitations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('admin_requested_by_user_id');
            $table->dropColumn('admin_outcome');
        });
    }
};
