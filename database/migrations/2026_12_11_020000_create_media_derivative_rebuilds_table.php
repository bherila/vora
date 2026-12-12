<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per derivative rebuild an administrator starts from
 * /admin/media/thumbnails (docs/media/thumbnail-rebuild.md). It records the
 * new object the browser uploads and the media state the rebuild was started
 * against, so a completion that lost a race is refused and its object removed,
 * and `media:prune-orphans` can delete the objects of rebuilds never finished.
 *
 * media_id and user_id are nulled, not cascaded, when their rows go: the
 * uploaded object still has to be cleaned up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_derivative_rebuilds', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 32);
            $table->string('disk', 64);
            $table->string('object_key');
            $table->string('reviewed_key')->nullable();
            $table->string('source_key', 1024);
            $table->string('expected_working_key', 1024)->nullable();
            $table->string('expected_reviewed_key', 1024)->nullable();
            $table->string('expected_moderation_status', 32);
            $table->json('issues')->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->string('status', 16);
            $table->string('error', 64)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_derivative_rebuilds');
    }
};
