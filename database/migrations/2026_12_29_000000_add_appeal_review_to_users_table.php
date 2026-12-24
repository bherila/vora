<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An administrator read the appeal and kept the sanction. The columns live
     * and go with `ban_appeal_message`: a new appeal, and anything that clears
     * the old one, empties them.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('ban_appeal_reviewed_at')->nullable();
            $table->foreignId('ban_appeal_reviewed_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            // For administrators only.
            $table->text('ban_appeal_review_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ban_appeal_reviewed_by_user_id');
            $table->dropColumn(['ban_appeal_reviewed_at', 'ban_appeal_review_note']);
        });
    }
};
