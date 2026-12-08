<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who may download an Event item's original file. events.original_downloads
 * is the organizers' default (everyone, or owners_and_organizers);
 * media.original_download is the uploader's per-item override (inherit, allow
 * or block). The defaults keep every existing item downloadable as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->string('original_downloads', 32)->default('everyone')->after('timezone');
        });
        Schema::table('media', function (Blueprint $table): void {
            $table->string('original_download', 16)->default('inherit')->after('photo_border_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn('original_download');
        });
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('original_downloads');
        });
    }
};
