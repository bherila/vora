<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // These fields were added to an already-shipped migration. Existing
        // installations need a new migration; fresh installations already have them.
        if (! Schema::hasColumn('media', 'multipart_expected_size_bytes')) {
            Schema::table('media', function (Blueprint $table): void {
                $table->unsignedBigInteger('multipart_expected_size_bytes')->nullable();
            });
        }

        if (! Schema::hasColumn('media', 'multipart_max_part_number')) {
            Schema::table('media', function (Blueprint $table): void {
                $table->unsignedInteger('multipart_max_part_number')->nullable();
            });
        }
    }

    public function down(): void
    {
        // These columns can belong to the original migration. Keep existing
        // upload metadata intact when rolling back this compatibility repair.
    }
};
