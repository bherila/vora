<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One viewer's own "Hide". Unrelated to moderation: an admin hiding an
        // upload from galleries is media.moderation_status.
        Schema::create('media_hides', function (Blueprint $table): void {
            $table->id();
            // Every row written by one Hide shares this; Unhide removes them together.
            $table->ulid('set_ulid');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            // Also hides versions that join this photo's group later.
            $table->boolean('whole_photo')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'media_id']);
            $table->index(['user_id', 'set_ulid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_hides');
    }
};
