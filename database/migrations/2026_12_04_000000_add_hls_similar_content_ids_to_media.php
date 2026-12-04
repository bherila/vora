<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Content ids the transcoder found perceptually similar to a video's own
     * (metadata.json `perceptualMatches`), cached when the video's content id
     * resolves. Null means the transcoder recorded none (an output from before
     * it wrote them); an empty list means it looked and found nothing. The
     * duplicate flags read it in both directions, so it is stored rather than
     * re-read from the bucket. hls_similarity_checked_at records that the
     * read happened (null: not yet, e.g. a video resolved before this column
     * existed or a storage error), which is what the scheduled backfill uses.
     */
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->json('hls_similar_content_ids')->nullable()->after('hls_checked_at');
            $table->timestamp('hls_similarity_checked_at')->nullable()->after('hls_similar_content_ids');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table): void {
            $table->dropColumn(['hls_similar_content_ids', 'hls_similarity_checked_at']);
        });
    }
};
