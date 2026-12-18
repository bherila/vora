<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only record of who changed site features and preferences, what
 * changed and when (Admin → Features and `ops:site-features --set`). The actor
 * is null-on-delete: erasing an account removes the link to it while the
 * record itself is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_feature_changes')) {
            return;
        }

        Schema::create('site_feature_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // The saved revision this change produced (App\Support\SiteFeatures::revision()).
            $table->unsignedInteger('revision');
            $table->string('source', 16);
            // [{kind: feature|preference, key, from, to}]
            $table->json('changes');
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    /** Keep the audit trail: a rollback must not erase who changed what. */
    public function down(): void {}
};
