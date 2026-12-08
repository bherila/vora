<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An Apple Live Photo's motion clip, stored as a companion object on the
 * still's photo row so the pair is one item everywhere. The clip lives on the
 * video disk (live_disk) under the video key layout, so its reviewed copy is
 * inside the transcoder's source prefix and gets an HLS rendition like any
 * reviewed video (live_hls_content_id). live_content_id is the identifier both
 * halves carry, verified at completion; null when the pair was matched by
 * file name. live_size_bytes counts toward storage with size_bytes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->string('live_disk', 32)->nullable()->after('thumbnail_key');
            $table->string('live_object_key')->nullable()->after('live_disk');
            $table->string('live_reviewed_object_key')->nullable()->after('live_object_key');
            $table->string('live_original_filename')->nullable()->after('live_reviewed_object_key');
            $table->string('live_mime_type', 100)->nullable()->after('live_original_filename');
            $table->unsignedBigInteger('live_size_bytes')->nullable()->after('live_mime_type');
            $table->unsignedBigInteger('live_expected_size_bytes')->nullable()->after('live_size_bytes');
            $table->unsignedInteger('live_duration_ms')->nullable()->after('live_expected_size_bytes');
            $table->string('live_content_id', 36)->nullable()->after('live_duration_ms');
            $table->string('live_hls_content_id')->nullable()->after('live_content_id');
            $table->timestamp('live_hls_checked_at')->nullable()->after('live_hls_content_id');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn([
                'live_disk', 'live_object_key', 'live_reviewed_object_key', 'live_original_filename', 'live_mime_type',
                'live_size_bytes', 'live_expected_size_bytes', 'live_duration_ms', 'live_content_id', 'live_hls_content_id', 'live_hls_checked_at',
            ]);
        });
    }
};
