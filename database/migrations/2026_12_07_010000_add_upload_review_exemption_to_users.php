<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An administrator's exemption from upload review for an account's own
 * profile, gallery and Library uploads. Event uploads keep their separate
 * exemption (event_uploads_auto_approved). Off by default; only an
 * administrator can change it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('uploads_auto_approved')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('uploads_auto_approved');
        });
    }
};
