<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per upload session (docs/media/upload-draft-review.md): the
 * browser's `upload_batch` id and where the owner means its files to go.
 * The private reserve checks duplicates in that destination and records it
 * here; Submit may choose another destination, re-checks in it and records
 * the final one. Resume lists a batch's unsubmitted uploads with this
 * destination, and discard removes only that batch's unsubmitted uploads.
 *
 * Media rows keep the id in `media.upload_batch`, which also groups a batch
 * into one feed update. A deleted event or collection leaves the batch with
 * no destination, so Submit must be given a new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upload_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('batch');
            $table->string('destination_kind', 16);
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('library_collection_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'batch']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_batches');
    }
};
