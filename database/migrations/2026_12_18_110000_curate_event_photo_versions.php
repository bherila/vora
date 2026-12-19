<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            // A presentation override is never evidence that two files have the same bytes.
            $table->ulid('curated_group_ulid')->nullable()->index();
            $table->boolean('version_cover')->default(false);
            $table->unsignedTinyInteger('photo_colour_score')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropIndex(['curated_group_ulid']);
            $table->dropColumn(['curated_group_ulid', 'version_cover', 'photo_colour_score']);
        });
    }
};
