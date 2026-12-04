<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Counters that let the two background media jobs say when a row is stuck,
 * instead of retrying it quietly forever:
 *
 * - derived_lookup_attempts: media:resolve-derived picks since the row last
 *   resolved a step (reset when one does); derived_lookup_alerted_at marks it
 *   as already raised, so it is raised once.
 * - processing_exclusion_failures: media:exclude-rejected writes that failed
 *   for this rejected video; the run that reaches the threshold raises it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->unsignedInteger('derived_lookup_attempts')->default(0)->after('derived_lookup_attempted_at');
            $table->timestamp('derived_lookup_alerted_at')->nullable()->after('derived_lookup_attempts');
            $table->unsignedSmallInteger('processing_exclusion_failures')->default(0)->after('processing_exclusion_attempted_at');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn(['derived_lookup_attempts', 'derived_lookup_alerted_at', 'processing_exclusion_failures']);
        });
    }
};
