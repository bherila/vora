<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When media:resolve-derived last picked the row up, whatever the outcome.
 * Its batches are ordered by this first, so rows whose lookups keep failing
 * (and so never advance their own checked timestamp) rotate to the back
 * instead of filling every batch. Null means never attempted: those go first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->timestamp('derived_lookup_attempted_at')->nullable()->after('processing_exclusion_attempted_at');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn('derived_lookup_attempted_at');
        });
    }
};
