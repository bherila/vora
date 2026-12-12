<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An admin's decision to show a photo whole although the image worker found a
 * solid border (MEDIA_PHOTO_BORDERS): photo_border_ignored_at is when, and
 * photo_border_ignored_by_user_id who. The measured border stays in
 * photo_border, so the decision can be undone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->timestamp('photo_border_ignored_at')->nullable()->after('photo_border_checked_at');
            $table->foreignId('photo_border_ignored_by_user_id')->nullable()->after('photo_border_ignored_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('photo_border_ignored_by_user_id');
            $table->dropColumn('photo_border_ignored_at');
        });
    }
};
