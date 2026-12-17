<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photo versions across uploaders (docs/event-photo-versions.md): the group a
 * photo joined when it was first shared with everyone who could see it, and a
 * file hash index to find byte-identical copies from other uploaders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->char('version_group_ulid', 26)->nullable();
            $table->index('version_group_ulid', 'media_version_group_index');
            $table->index('file_hash', 'media_file_hash_index');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropIndex('media_version_group_index');
            $table->dropIndex('media_file_hash_index');
            $table->dropColumn('version_group_ulid');
        });
    }
};
