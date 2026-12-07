<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ledger for `media:rekey-opaque`: one row per media key column moved from a
 * legacy key (one with the uploader's user id in it) to its opaque copy. The
 * separate `--delete-old` pass reads it to remove the legacy objects only once
 * their row has switched, and marks them deleted, so both passes can resume.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_key_moves', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->string('column', 32);
            $table->string('disk', 64);
            $table->string('old_key');
            $table->string('new_key');
            $table->timestamp('moved_at');
            $table->timestamp('old_deleted_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_key_moves');
    }
};
