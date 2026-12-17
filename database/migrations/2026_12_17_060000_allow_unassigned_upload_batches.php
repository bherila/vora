<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upload_batches', function (Blueprint $table): void {
            $table->string('destination_kind', 16)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('upload_batches')->whereNull('destination_kind')->exists()) {
            throw new RuntimeException('Unassigned upload batches cannot be given a destination on rollback.');
        }
        Schema::table('upload_batches', function (Blueprint $table): void {
            $table->string('destination_kind', 16)->nullable(false)->change();
        });
    }
};
