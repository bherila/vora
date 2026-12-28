<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One link many guests can use to join an Event. The code is encrypted, and cleared once
        // the link is over.
        Schema::create('event_guest_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->string('oauth_provider', 64);
            $table->unsignedBigInteger('provider_code_id');
            $table->char('code_hash', 64)->unique();
            $table->text('code')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedInteger('max_uses');
            // As the provider last counted them.
            $table->unsignedInteger('uses')->default(0);
            $table->dateTime('expires_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['oauth_provider', 'provider_code_id']);
            $table->index(['active', 'expires_at']);
        });

        // Whom a link has added to an Event, or will once their account can join (settled_at is
        // null until then). Someone removed from a guest list gets a settled row too, so no link
        // adds them again.
        Schema::create('event_guest_joins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_guest_link_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('joined_at')->nullable();
            $table->dateTime('settled_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_guest_joins');
        Schema::dropIfExists('event_guest_links');
    }
};
