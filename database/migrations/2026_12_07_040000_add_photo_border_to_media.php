<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A photo's solid border as measured by the image-hashing worker
 * (MEDIA_PHOTO_BORDERS). photo_border is {crop: {x, y, width, height},
 * aspect_ratio}, the picture inside the border as fractions of the upright
 * image, or {crop: null} when the worker found none or could not measure the
 * image; null means not measured yet. photo_border_checked_at is when the
 * worker's mapping was last read for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->json('photo_border')->nullable()->after('pdq_checked_at');
            $table->timestamp('photo_border_checked_at')->nullable()->after('photo_border');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn(['photo_border', 'photo_border_checked_at']);
        });
    }
};
