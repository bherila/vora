<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Storage upload identifiers are opaque. The API already accepts up to
        // 1024 characters; a 255-character database field cannot round-trip them.
        Schema::table('media', function (Blueprint $table): void {
            $table->text('multipart_upload_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Shrinking this column could truncate active upload identifiers.
    }
};
