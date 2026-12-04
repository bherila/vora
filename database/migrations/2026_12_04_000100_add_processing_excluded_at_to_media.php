<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a rejected video's original was marked for the transcoder to skip
 * (media:exclude-rejected). Null on a rejected video means not marked yet,
 * so existing rejected rows are picked up by the first run.
 * processing_exclusion_attempted_at is when a run last tried, whatever the
 * outcome: runs take the least recently attempted rows first, so writes that
 * keep failing rotate behind the rest of the backlog.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->timestamp('processing_excluded_at')->nullable()->after('hls_similarity_checked_at');
            $table->timestamp('processing_exclusion_attempted_at')->nullable()->after('processing_excluded_at');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn(['processing_excluded_at', 'processing_exclusion_attempted_at']);
        });
    }
};
