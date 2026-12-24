<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Appeals that a lifted or new sanction, or a newer appeal, would have cleared
 * while the account was on legal hold (docs/conventions/moderation.md#appeals).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_appeals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->timestamp('kept_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_appeals');
    }
};
