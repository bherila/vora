<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One feed update per upload batch.
 *
 * `upload_batch` is the id the upload dialog gives every file it sends
 * together. `announcement_post_id` is the feed update a gallery item belongs
 * to, which may announce several items. It is kept apart from
 * `canonical_post_id`, the item's own discussion, so each photo in a shared
 * update keeps its own comment thread. Existing single-item announcements keep
 * using `canonical_post_id` alone and are not backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->uuid('upload_batch')->nullable();
            $table->foreignId('announcement_post_id')->nullable()->constrained('posts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropForeign(['announcement_post_id']);
            $table->dropColumn(['upload_batch', 'announcement_post_id']);
        });
    }
};
