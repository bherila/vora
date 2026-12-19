<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provider identities an administrator purged: no account is created for one
 * at sign-in until an administrator allows it again (docs/auth-modes.md).
 *
 * Keyed on provider and subject only. No email or name is kept; the former
 * account id is a plain number, kept to match admin audit records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refused_sign_ins', function (Blueprint $table): void {
            $table->id();
            $table->string('oauth_provider', 64);
            $table->string('oauth_subject', 255);
            $table->unsignedBigInteger('purged_user_id')->nullable();
            $table->foreignId('refused_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['oauth_provider', 'oauth_subject'], 'refused_sign_ins_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refused_sign_ins');
    }
};
