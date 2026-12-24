<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Links people here made to invite one person, through the identity provider. The code and
        // the provider's address are encrypted, and cleared once the link is over.
        Schema::create('invite_links', function (Blueprint $table): void {
            $table->id();
            $table->string('oauth_provider', 64);
            $table->unsignedBigInteger('provider_link_id');
            $table->foreignId('inviter_user_id')->constrained('users')->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->text('code')->nullable();
            $table->text('provider_url')->nullable();
            $table->string('status', 16)->default('active');
            // Not timestamp(): MariaDB may move a table's first one whenever its row changes.
            $table->dateTime('expires_at');
            $table->dateTime('status_checked_at')->nullable();
            $table->timestamps();

            $table->unique(['oauth_provider', 'provider_link_id']);
            $table->index(['status', 'status_checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invite_links');
    }
};
