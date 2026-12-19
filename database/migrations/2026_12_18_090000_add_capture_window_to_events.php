<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The per-Event capture-time rule (App\Services\Events\EventCaptureWindow):
 * null leaves it off; 0–48 refuses Event uploads taken more than that many
 * hours before the start or after the end.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->unsignedTinyInteger('capture_window_hours')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('capture_window_hours');
        });
    }
};
