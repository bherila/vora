<?php

namespace Tests\Feature\Media;

use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PhotoBorderReportTest extends TestCase
{
    use RefreshDatabase;

    private const HASH = 'abababababababababababababababababababababababababababababababab';

    /** @param  array<string, mixed>  $attributes */
    private function photo(array $attributes = []): Media
    {
        return Media::factory()->for(User::factory()->approved())->approved()->create($attributes + ['pdq_hash' => self::HASH]);
    }

    /** @return array<string, mixed> */
    private function cropped(float $height): array
    {
        return ['crop' => ['x' => 0, 'y' => (1 - $height) / 2, 'width' => 1, 'height' => $height], 'aspect_ratio' => 2.0];
    }

    public function test_it_counts_each_state_and_lists_the_boldest_crops_first(): void
    {
        config(['media.photo_borders' => 'detect']);
        $this->photo(['pdq_hash' => null]);
        $this->photo();
        $this->photo(['photo_border' => ['crop' => null]]);
        $this->photo(['photo_border' => ['crop' => null, 'failed' => true]]);
        $mild = $this->photo(['photo_border' => $this->cropped(0.9), 'border_pdq_hash' => str_repeat('c', 64)]);
        $bold = $this->photo(['photo_border' => $this->cropped(0.5), 'photo_border_ignored_at' => now(), 'border_pdq_pending' => true]);
        // Rejected photos are never read, so they are not counted.
        Media::factory()->for(User::factory()->approved())->rejected()->create(['pdq_hash' => self::HASH]);
        // Videos have no border.
        Media::factory()->for(User::factory()->approved())->video()->approved()->create();

        $this->assertSame(0, Artisan::call('media:border-report', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);

        $this->assertSame('detect', $report['mode']);
        $this->assertSame([
            'photos' => 6, 'hashed' => 5, 'measured' => 4, 'not_measured' => 1,
            'with_border' => 2, 'without_border' => 1, 'failed' => 1, 'shown_whole' => 1,
            'picture_hashed' => 1, 'picture_hash_pending' => 1,
        ], $report['counts']);
        $this->assertSame([$bold->ulid, $mild->ulid], array_column($report['most_cropped'], 'ulid'));
        $this->assertEquals([50, 90], array_column($report['most_cropped'], 'kept_percent'));
        $this->assertSame([true, false], array_column($report['most_cropped'], 'shown_whole'));
        $this->assertStringEndsWith('/m/'.$bold->ulid, $report['most_cropped'][0]['url']);
    }

    public function test_the_table_warns_while_borders_are_off(): void
    {
        config(['media.photo_borders' => 'off']);
        $this->photo(['photo_border' => $this->cropped(0.5)]);

        $this->artisan('media:border-report', ['--samples' => 1])
            ->expectsOutputToContain('MEDIA_PHOTO_BORDERS: off')
            ->expectsOutputToContain('set MEDIA_PHOTO_BORDERS=detect')
            ->expectsOutputToContain('Most cropped')
            ->assertSuccessful();
    }
}
