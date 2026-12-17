<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_objects', function (Blueprint $table): void {
            // One active verified object per disk, type, length and digest.
            $table->char('dedup_identity', 64)->nullable()->unique();
            $table->dateTime('verification_attempted_at')->nullable();
            $table->dateTime('taken_down_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media_objects', function (Blueprint $table): void {
            $table->dropUnique(['dedup_identity']);
            $table->dropColumn(['dedup_identity', 'verification_attempted_at', 'taken_down_at']);
        });
    }
};
