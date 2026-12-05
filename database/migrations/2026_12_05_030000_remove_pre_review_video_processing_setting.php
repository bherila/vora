<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Every video awaiting review now gets its review copy as soon as its upload
 * completes, so the "Process videos before review" setting is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->where('key', 'pre_review_video_processing')->delete();
        Cache::forget('setting:pre_review_video_processing');
    }

    public function down(): void
    {
        // Nothing reads the setting any more.
    }
};
