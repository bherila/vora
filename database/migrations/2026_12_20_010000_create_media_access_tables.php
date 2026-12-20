<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who viewed, played and downloaded what (media_access_events, pruned after a
 * retention period, admins only), and per-item daily counts anyone who can
 * see an item may read (media_daily_stats, kept). No IP addresses: the
 * security trail for playback stays in media_playback_audit_logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_access_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // view, play, download, archive_download, share_view
            $table->string('kind', 24);
            $table->date('day');
            // Views and plays count once per person, item and day.
            $table->string('dedupe_key', 120)->nullable()->unique();
            $table->unsignedBigInteger('bytes_sent')->nullable();
            $table->boolean('completed')->nullable();
            $table->timestamps();

            $table->index(['media_id', 'kind', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('media_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('views')->default(0);
            $table->unsignedInteger('plays')->default(0);
            $table->unsignedInteger('downloads')->default(0);
            $table->unsignedBigInteger('bytes_sent')->default(0);
            $table->timestamps();

            $table->unique(['media_id', 'day']);
            $table->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_daily_stats');
        Schema::dropIfExists('media_access_events');
    }
};
