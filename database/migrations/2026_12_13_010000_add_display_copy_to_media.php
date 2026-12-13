<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A photo's display copy: a JPEG of at most 2048 pixels on its longest edge,
 * made in the uploader's browser, that viewers, item pages and share links
 * show instead of the original (docs/media/storage-and-buckets.md, "Display
 * copies"). It lives on the thumbnail disk with its own immutable reviewed
 * copy, like the thumbnail. Its width and height are read from the landed
 * bytes at completion; null when unknown.
 *
 * A HEIC/HEIF photo used to keep its 2048-pixel JPEG preview in the thumbnail
 * slot, so its grid tile loaded the preview. That preview is a display copy,
 * so it moves to the display columns here and the thumbnail slot is left
 * empty: listings fall back to the display copy until the admin rebuild tool
 * makes a 480-pixel thumbnail for it. No object is copied or deleted.
 */
return new class extends Migration
{
    private const HEIF_MIME_TYPES = ['image/heic', 'image/heif'];

    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->string('display_key')->nullable()->after('thumbnail_key');
            $table->string('reviewed_display_key')->nullable()->after('reviewed_thumbnail_key');
            $table->unsignedInteger('display_width')->nullable()->after('display_key');
            $table->unsignedInteger('display_height')->nullable()->after('display_width');
        });

        DB::table('media')
            ->where('type', 'photo')
            ->whereRaw('LOWER(mime_type) IN (?, ?)', self::HEIF_MIME_TYPES)
            ->whereNull('display_key')
            ->whereNotNull('thumbnail_key')
            // MariaDB assigns left to right: copy before clearing.
            ->update([
                'display_key' => DB::raw('thumbnail_key'),
                'reviewed_display_key' => DB::raw('reviewed_thumbnail_key'),
                'thumbnail_key' => null,
                'reviewed_thumbnail_key' => null,
            ]);
    }

    public function down(): void
    {
        // Return each HEIC/HEIF preview to the thumbnail slot it came from,
        // where an older release expects it; a 480-pixel thumbnail made since
        // is dropped from the row (its object stays in storage).
        DB::table('media')
            ->where('type', 'photo')
            ->whereRaw('LOWER(mime_type) IN (?, ?)', self::HEIF_MIME_TYPES)
            ->whereNotNull('display_key')
            ->update([
                'thumbnail_key' => DB::raw('display_key'),
                'reviewed_thumbnail_key' => DB::raw('reviewed_display_key'),
            ]);

        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn(['display_key', 'reviewed_display_key', 'display_width', 'display_height']);
        });
    }
};
