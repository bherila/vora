<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opt-in reminders for interrupted uploads (docs/media/upload-draft-review.md).
 *
 * `push_subscriptions.upload_reminders_at` records that the owner chose upload
 * reminders on that device; null means off. Removing the subscription removes
 * the choice and every tracking row for it.
 *
 * `upload_reminders` holds one row per account and upload batch while the
 * page reports a transfer: counts and timestamps only, never names, paths,
 * destinations or URLs. Rows expire; the scheduler prunes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $connection = config('webpush.database_connection');
        $subscriptions = (string) config('webpush.table_name');

        Schema::connection($connection)->table($subscriptions, function (Blueprint $table): void {
            $table->timestamp('upload_reminders_at')->nullable();
        });

        Schema::create('upload_reminders', function (Blueprint $table) use ($subscriptions): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('push_subscription_id')->constrained($subscriptions)->cascadeOnDelete();
            $table->uuid('batch');
            // HMAC of the session that reported it, so sign-out and another
            // account on the device end it. Never the session id itself.
            $table->char('session_key', 64)->nullable();
            $table->string('state', 16);
            $table->unsignedInteger('remaining')->default(0);
            $table->unsignedBigInteger('progress')->default(0);
            $table->unsignedBigInteger('seq')->default(0);
            // DATETIME, not TIMESTAMP: MariaDB without explicit_defaults_for_timestamp
            // would make a NOT NULL TIMESTAMP update itself on every write.
            $table->dateTime('last_activity_at');
            $table->timestamp('reminded_at')->nullable();
            $table->dateTime('expires_at');
            $table->timestamps();
            $table->unique(['user_id', 'batch']);
            $table->index(['state', 'reminded_at', 'last_activity_at']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_reminders');
        Schema::connection(config('webpush.database_connection'))->table((string) config('webpush.table_name'), function (Blueprint $table): void {
            $table->dropColumn('upload_reminders_at');
        });
    }
};
