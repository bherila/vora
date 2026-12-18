<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_requests', function (Blueprint $table): void {
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 12);
            $table->timestamps();
            $table->primary(['sender_id', 'recipient_id']);
            $table->index(['recipient_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_requests');
    }
};
