<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The photos and videos organizers pinned above an Event's gallery. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_media_pins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->foreignId('pinned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['event_id', 'media_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_media_pins');
    }
};
