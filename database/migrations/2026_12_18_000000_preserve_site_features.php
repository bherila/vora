<?php

use App\Support\SiteFeatures;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Saves an existing installation's current features and site preferences, as
 * its APP_PROFILE and MODULE_* settings resolve them now, so that later
 * changes to those defaults cannot change the site. A saved state is never
 * replaced. A fresh installation (no accounts yet) saves nothing and follows
 * its deployment defaults until an operator or admin saves a choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('users')->exists()) {
            app(SiteFeatures::class)->initialize();
        }
    }

    /** Keep saved choices: releases before this one ignore the row. */
    public function down(): void {}
};
