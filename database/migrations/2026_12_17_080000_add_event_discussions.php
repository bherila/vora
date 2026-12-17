<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->boolean('discussions_enabled')->default(true);
        });
        Schema::table('posts', function (Blueprint $table): void {
            $table->foreignId('event_media_id')->nullable()->unique()->constrained('media')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->dropForeign(['event_media_id']);
            $table->dropUnique(['event_media_id']);
            $table->dropColumn('event_media_id');
        });
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('discussions_enabled'));
    }
};
