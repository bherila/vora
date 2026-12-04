<?php

namespace Tests\Feature\Media;

use App\Models\Media;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MultipartUploadIdentifierMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{bool}> */
    public static function schemaStates(): array
    {
        return ['legacy varchar' => [true], 'fresh installation' => [false]];
    }

    #[DataProvider('schemaStates')]
    public function test_identifier_widening_preserves_existing_sessions_and_round_trips_the_api_limit(bool $legacy): void
    {
        $media = Media::factory()->video()->pendingUpload()->create(['multipart_upload_id' => 'synthetic-existing-upload']);
        if ($legacy) {
            Schema::table('media', static function (Blueprint $table): void {
                $table->string('multipart_upload_id')->nullable()->change();
            });
        }
        $migration = require database_path('migrations/2026_12_04_033624_widen_media_multipart_upload_identifier.php');
        $migration->up();

        $this->assertSame('text', Schema::getColumnType('media', 'multipart_upload_id'));
        $this->assertSame('synthetic-existing-upload', $media->fresh()->multipart_upload_id);
        $media->multipart_upload_id = str_repeat('u', 1024);
        $media->save();
        $this->assertSame(str_repeat('u', 1024), $media->fresh()->multipart_upload_id);

        $migration->up();
        $migration->down();
        $this->assertSame('text', Schema::getColumnType('media', 'multipart_upload_id'));
        $this->assertSame(str_repeat('u', 1024), $media->fresh()->multipart_upload_id);
        $media->multipart_upload_id = null;
        $media->save();
        $this->assertNull($media->fresh()->multipart_upload_id);
    }
}
