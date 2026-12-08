<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The original video's display size and frame rate, copied from the
 * transcoder's metadata.json (source.width/height, source.frameRate) by
 * HlsService::ensureVideoMetadata. They drive the 4K and high-frame-rate
 * badges and filters, which describe the original download, not the
 * renditions (which stop at 1080p). video_fps is video_frame_rate as a
 * number, so the filter is a plain comparison. Null means not read yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->unsignedInteger('video_width')->nullable()->after('video_frame_rate');
            $table->unsignedInteger('video_height')->nullable()->after('video_width');
            $table->decimal('video_fps', 8, 3)->nullable()->after('video_height');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn(['video_width', 'video_height', 'video_fps']);
        });
    }
};
