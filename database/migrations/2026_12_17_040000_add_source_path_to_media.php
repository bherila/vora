<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `source_path` is where an uploaded file sat inside the folder its owner
 * chose (for example `Trip/Day 1/IMG_0001.jpg`), so a big folder dump can be
 * sorted into Events and collections later. Uploader-only, like
 * `reported_captured_at`: it is hidden on the model, presented only in
 * MediaPresenter::uploaderOnly(), never used for ZIP entry names, and cleared
 * when a row is anonymised. PrivateUploadRequest bounds it to 1024 characters
 * and 32 segments; a text column keeps the wide media row within MariaDB's
 * row-size limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->text('source_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn('source_path');
        });
    }
};
