<?php

namespace Tests\Feature\Media;

use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MultipartSchemaUpgradeTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{bool, bool}> */
    public static function existingColumns(): array
    {
        return [
            'legacy installation' => [false, false],
            'size column already present' => [true, false],
            'part limit already present' => [false, true],
            'fresh installation' => [true, true],
        ];
    }

    #[DataProvider('existingColumns')]
    public function test_repair_preserves_existing_media_and_allows_uploads(bool $hasSize, bool $hasPartLimit): void
    {
        $owner = User::factory()->approved()->create();
        $existing = Media::factory()->create([
            'user_id' => $owner->id,
            'title' => 'Synthetic existing media',
            'multipart_expected_size_bytes' => 8192,
            'multipart_max_part_number' => 3,
        ]);
        $drop = [];
        if (! $hasSize) {
            $drop[] = 'multipart_expected_size_bytes';
        }
        if (! $hasPartLimit) {
            $drop[] = 'multipart_max_part_number';
        }
        if ($drop !== []) {
            Schema::table('media', static function (Blueprint $table) use ($drop): void {
                $table->dropColumn($drop);
            });
        }

        $migration = require database_path('migrations/2026_12_03_224023_repair_media_multipart_size_columns.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn('media', 'multipart_expected_size_bytes'));
        $this->assertTrue(Schema::hasColumn('media', 'multipart_max_part_number'));
        $row = DB::table('media')->where('id', $existing->id)->sole();
        $this->assertSame('Synthetic existing media', $row->title);
        $this->assertSame($existing->object_key, $row->object_key);
        $this->assertSame($hasSize ? 8192 : null, $row->multipart_expected_size_bytes);
        $this->assertSame($hasPartLimit ? 3 : null, $row->multipart_max_part_number);

        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->once()->andReturn([
                'url' => 'https://storage.example.test/upload',
                'headers' => ['Content-Type' => 'image/jpeg'],
            ]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
        $this->actingAs($owner)->postJson('/api/media', [
            'type' => 'photo',
            'filename' => 'synthetic-upload.jpg',
            'content_type' => 'image/jpeg',
            'size' => 2048,
            'audience' => 'everyone',
        ])->assertCreated()->assertJsonPath('success', true)
            ->assertJsonPath('upload_url', 'https://storage.example.test/upload');
        $this->assertDatabaseHas('media', ['user_id' => $owner->id, 'original_filename' => 'synthetic-upload.jpg', 'multipart_expected_size_bytes' => 2048]);

        $migration->down();
        $this->assertTrue(Schema::hasColumn('media', 'multipart_expected_size_bytes'));
        $this->assertTrue(Schema::hasColumn('media', 'multipart_max_part_number'));
    }
}
