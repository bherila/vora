<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotency for Submit (POST /api/uploads/commit). A batch is submitted in
 * calls of at most 100 files, each with its own request id: retrying a call
 * replays its recorded result, never applying it twice or skipping another
 * call's files. `fingerprint` is a hash of the call's input, so a request id
 * reused for different input is refused rather than replayed. Only calls that
 * succeeded are recorded; a refused call can be retried as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upload_submit_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->uuid('batch');
            $table->char('fingerprint', 64);
            $table->json('response');
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_submit_requests');
    }
};
