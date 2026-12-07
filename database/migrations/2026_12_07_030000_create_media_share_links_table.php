<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public, read-only links to one gallery item, for people without an
 * account. An administrator allows an account to create them
 * (users.share_links_enabled). Every link expires; every visit re-checks it.
 *
 * The token is looked up by its SHA-256 hash. The encrypted copy lets the
 * creator copy the link again; it is never shown to anyone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('share_links_enabled')->default(false);
        });

        Schema::create('media_share_links', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('view_count')->default(0);
            $table->timestamp('last_viewed_at')->nullable();
            $table->timestamps();

            $table->index(['media_id', 'expires_at']);
            $table->index(['created_by_user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_share_links');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('share_links_enabled');
        });
    }
};
