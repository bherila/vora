<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Upload now, share on Submit (docs/media/upload-draft-review.md).
 *
 * `submitted_at` is when the owner pressed Submit for an upload reserved in
 * private mode, or when any other upload was created. It drives a "Not
 * submitted" badge, a filter and counts for the owner, and keeps an upload
 * out of the feed until it is submitted. It is never a visibility gate; an
 * unsubmitted upload is an ordinary private ("Only me") gallery item. Every existing row was uploaded straight to its
 * destination, so it is backfilled as submitted when it was created, and new
 * rows are stamped by the model unless they are reserved in private mode.
 *
 * `reported_captured_at` keeps the capture time the browser read from the
 * file, verbatim, for a private upload. EXIF times often carry no offset, so
 * it is parsed only when Submit turns the upload into Event media and the
 * Event's time zone is known. Owner-only, like the original filename.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->timestamp('submitted_at')->nullable();
            $table->string('reported_captured_at', 40)->nullable();
            $table->index(['user_id', 'submitted_at'], 'media_user_submitted_index');
        });

        DB::table('media')->whereNull('submitted_at')
            ->update(['submitted_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropIndex('media_user_submitted_index');
            $table->dropColumn(['submitted_at', 'reported_captured_at']);
        });
    }
};
