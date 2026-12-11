<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            // The share of a bordered photo's area its crop keeps (width ×
            // height of photo_border.crop), null without a crop: admin review
            // lists bordered photos boldest crop first without reading JSON in
            // SQL.
            $table->float('photo_border_kept')->nullable()->after('border_pdq_pending')->index();
        });

        DB::table('media')->whereNotNull('photo_border')->select(['id', 'photo_border'])
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $border = json_decode((string) $row->photo_border, true);
                    $crop = is_array($border) ? ($border['crop'] ?? null) : null;
                    if (is_array($crop) && is_numeric($crop['width'] ?? null) && is_numeric($crop['height'] ?? null)) {
                        DB::table('media')->where('id', $row->id)
                            ->update(['photo_border_kept' => round((float) $crop['width'] * (float) $crop['height'], 6)]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropIndex(['photo_border_kept']);
            $table->dropColumn('photo_border_kept');
        });
    }
};
