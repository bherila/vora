<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a rejected video's original was marked for the transcoder to skip
 * (media:exclude-rejected). Null on a rejected video means not marked yet,
 * so existing rejected rows are picked up by the first run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->timestamp('processing_excluded_at')->nullable()->after('hls_similarity_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn('processing_excluded_at');
        });
    }
};
