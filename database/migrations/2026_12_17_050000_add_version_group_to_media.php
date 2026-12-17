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
            $table->char('version_sha256', 64)->nullable()->index();
            $table->char('version_hash', 44)->nullable()->index();
            $table->unsignedInteger('version_width')->nullable();
            $table->unsignedInteger('version_height')->nullable();
            $table->timestamp('version_attempted_at')->nullable();
            $table->boolean('version_inherited')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropIndex('media_version_group_index');
            $table->dropIndex(['version_sha256']);
            $table->dropIndex(['version_hash']);
            $table->dropColumn(['version_sha256', 'version_hash', 'version_width', 'version_height', 'version_attempted_at', 'version_inherited']);
            $table->dropColumn('version_group_ulid');
        });
    }
};
