<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Guests an administrator chose to run the Event (EventAccess::canManage). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_user', function (Blueprint $table): void {
            $table->boolean('is_host')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('event_user', function (Blueprint $table): void {
            $table->dropColumn('is_host');
        });
    }
};
