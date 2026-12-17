<?php

use App\Models\MediaObject;
use App\Services\Media\MediaObjectService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_objects', function (Blueprint $table): void {
            $table->id();
            $table->char('locator', 64)->unique();
            $table->string('disk', 64);
            $table->string('key', 1024);
            $table->string('kind', 32);
            $table->char('sha256', 64)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->dateTime('put_until')->nullable();
            // Transactional outbox. A pending delete survives process death,
            // queue failure and an unsuccessful storage request.
            $table->dateTime('delete_after')->nullable()->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('retired_at')->nullable();
        });
        Schema::table('media', function (Blueprint $table): void {
            foreach (MediaObject::SLOTS as [$fk]) {
                $table->foreignId($fk)->nullable()->index()->constrained('media_objects')->restrictOnDelete();
            }
        });
        Schema::create('media_rebuild_objects', function (Blueprint $table): void {
            $table->foreignId('rebuild_id')->constrained('media_derivative_rebuilds')->cascadeOnDelete();
            $table->foreignId('object_id')->constrained('media_objects')->restrictOnDelete();
            $table->primary(['rebuild_id', 'object_id']);
            $table->index('object_id');
        });
        $objects = app(MediaObjectService::class);
        DB::table('media')->select('id')->chunkById(250, function ($rows) use ($objects): void {
            DB::transaction(function () use ($rows, $objects): void {
                foreach (DB::table('media')->whereIn('id', $rows->pluck('id'))->lockForUpdate()->get() as $row) {
                    $objects->backfill($row);
                }
            });
        });
        foreach (DB::table('media_derivative_rebuilds')->whereIn('status', ['started', 'uploading'])->lazyById() as $row) {
            DB::transaction(fn () => $objects->pinRebuild($row));
        }
        foreach (DB::table('media_key_moves')->whereNull('old_deleted_at')->lazyById() as $move) {
            $objects->register($move->disk, $move->old_key, 'legacy');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_rebuild_objects');
        Schema::table('media', function (Blueprint $table): void {
            foreach (MediaObject::SLOTS as [$fk]) {
                $table->dropConstrainedForeignId($fk);
            }
        });
        Schema::dropIfExists('media_objects');
    }
};
