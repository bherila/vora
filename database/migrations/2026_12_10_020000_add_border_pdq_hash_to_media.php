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
            // The image worker's PDQ hash of the picture inside a solid border,
            // so the same picture with and without its border is found as a
            // duplicate.
            $table->char('border_pdq_hash', 64)->nullable()->after('photo_border_ignored_by_user_id');
            // A border was read before the worker hashed the picture inside it;
            // the derived-media sweep reads the mapping again until it has.
            $table->boolean('border_pdq_pending')->default(false)->after('border_pdq_hash');
        });

        // Borders read before this: those with a crop are waiting for the
        // worker's picture hash.
        DB::table('media')->whereNotNull('photo_border')->select(['id', 'photo_border'])
            ->chunkById(500, function ($rows): void {
                $ids = [];
                foreach ($rows as $row) {
                    $border = json_decode((string) $row->photo_border, true);
                    if (is_array($border) && is_array($border['crop'] ?? null)) {
                        $ids[] = $row->id;
                    }
                }
                if ($ids !== []) {
                    DB::table('media')->whereIn('id', $ids)->update(['border_pdq_pending' => true]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropColumn(['border_pdq_hash', 'border_pdq_pending']);
        });
    }
};
