<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 40);
            $table->string('slug', 120)->unique();
            $table->boolean('promoted')->default(false);
        });
        DB::table('media_tags')->insert(['slug' => 'official', 'name' => 'Official', 'promoted' => true]);

        Schema::create('media_tag_assignments', function (Blueprint $table): void {
            $table->foreignId('media_id')->constrained('media')->cascadeOnDelete();
            $table->foreignId('media_tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['media_id', 'media_tag_id']);
            $table->index(['media_tag_id', 'media_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_tag_assignments');
        Schema::dropIfExists('media_tags');
    }
};
