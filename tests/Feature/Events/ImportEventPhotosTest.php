<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\LocalPhoto;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ImportEventPhotosTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private bool $storageDown = false;

    private User $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        Notification::fake();
        Sleep::fake();
        Storage::fake('photos');
        Storage::fake('s3');
        // Signed URLs name their disk and key; the fake storage endpoint
        // stores each PUT body there, as R2 would.
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(fn (string $disk, string $key, string $type): array => [
                'url' => "https://storage.example.test/{$disk}/{$key}", 'headers' => ['Content-Type' => $type],
            ]);
        });
        Http::fake(['storage.example.test/*' => function (Request $request) {
            if ($this->storageDown) {
                return Http::response('', 503);
            }
            [$disk, $key] = explode('/', ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/'), 2);
            Storage::disk($disk)->put($key, $request->body());

            return Http::response('', 200);
        }]);
        $this->admin = User::factory()->admin()->approved()->create(['email' => 'organizer@example.test']);
        $this->event = Event::create(['name' => 'Ceremony', 'visibility' => 'everyone', 'timezone' => 'America/Denver']);
        $this->dir = sys_get_temp_dir().'/vora-import-'.uniqid();
        File::ensureDirectoryExists($this->dir.'/b');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_it_uploads_a_folder_in_path_order_and_a_rerun_skips_what_is_already_there(): void
    {
        $this->jpeg('b/0002.jpg', 600, 400, exif: ['orientation' => 6, 'taken' => '2026:10:03 13:09:33', 'offset' => '-07:00', 'make' => 'Canon']);
        $this->jpeg('0001.jpg', 300, 200, seed: 2);
        $this->jpeg('0001copy.jpg', 300, 200, seed: 3);
        file_put_contents($this->dir.'/notes.txt', 'not a photo');

        $this->artisan('events:import-photos', ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'organizer@example.test', '--exclude' => ['*copy.jpg']])
            ->assertExitCode(0);

        $media = Media::query()->orderBy('id')->get();
        $this->assertSame(['0001.jpg', '0002.jpg'], $media->pluck('original_filename')->all());
        $rotated = $media[1];
        $this->assertSame(MediaPurpose::Event, $rotated->purpose);
        $this->assertSame($this->event->id, $rotated->event_id);
        $this->assertSame('ready', $rotated->upload_status);
        $this->assertSame(ModerationStatus::Pending, $rotated->moderation_status);
        $this->assertSame(hash_file('sha256', $this->dir.'/b/0002.jpg'), $rotated->file_hash);
        $this->assertSame(hash_file('sha256', $this->dir.'/b/0002.jpg'), hash('sha256', Storage::disk('photos')->get($rotated->object_key)));
        // Upright dimensions, as a browser decodes an EXIF-rotated photo.
        $this->assertSame([400, 600], [$rotated->photo_width, $rotated->photo_height]);
        $this->assertSame(['has_gps' => false, 'has_capture_time' => true, 'has_camera' => true], $rotated->photo_metadata);
        $this->assertSame('2026-10-03 20:09:33', $rotated->captured_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(32, strlen((string) base64_decode((string) $rotated->perceptual_hash, true)));
        $thumbnail = getimagesizefromstring((string) Storage::disk('photos')->get((string) $rotated->thumbnail_key));
        $this->assertSame([320, 480], [$thumbnail[0], $thumbnail[1]]);

        $this->artisan('events:import-photos', ['event' => $this->event->ulid, 'paths' => [$this->dir.'/0001.jpg', $this->dir.'/b'], '--as' => 'organizer@example.test'])
            ->expectsOutputToContain('already in the Event as '.$media[0]->ulid)
            ->assertExitCode(0);
        $this->assertSame(2, Media::query()->count());
    }

    public function test_a_re_encoded_photo_joins_its_earlier_version_and_approve_publishes_both(): void
    {
        $this->jpeg('a-first.jpg', 640, 480, quality: 95);
        // The photographer's smaller, recompressed export of the same picture.
        $original = imagecreatefromjpeg($this->dir.'/a-first.jpg');
        $this->assertInstanceOf(\GdImage::class, $original);
        imagejpeg(imagescale($original, 320), $this->dir.'/b/second.jpg', 60);

        $this->artisan('events:import-photos', ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'organizer@example.test', '--approve' => true])
            ->assertExitCode(0);

        [$first, $second] = Media::query()->orderBy('id')->get()->all();
        $this->assertSame($first->ulid, $second->photo_group_ulid);
        $this->assertSame([ModerationStatus::Approved, ModerationStatus::Approved], [$first->moderation_status, $second->moderation_status]);
        $this->assertSame($this->admin->id, $first->moderated_by_user_id);
        $this->assertNotNull($first->reviewed_object_key);
    }

    public function test_version_suffix_adds_an_edit_to_its_named_photo_even_when_it_looks_like_another(): void
    {
        $this->jpeg('0001.jpg', 640, 480, seed: 2);
        $this->jpeg('0002.jpg', 640, 480, seed: 7);
        $arguments = ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'organizer@example.test', '--approve' => true];
        $this->artisan('events:import-photos', $arguments)->assertExitCode(0);
        [$first, $second] = Media::query()->orderBy('id')->get()->all();
        $this->assertNull($second->photo_group_ulid);
        // Another account's photo of the same name is never the target.
        $guest = User::factory()->approved()->create();
        Media::factory()->for($guest)->create(['event_id' => $this->event->id, 'purpose' => MediaPurpose::Event, 'type' => 'photo',
            'original_filename' => '0003.jpg', 'upload_status' => 'ready']);

        // 0002copy is pixel-for-pixel 0001, so its hash alone would join 0001;
        // 0003copy has no photo of this account to join; 0001copy is unrelated art.
        File::ensureDirectoryExists($this->dir.'/edits');
        imagejpeg(imagecreatefromjpeg($this->dir.'/0001.jpg'), $this->dir.'/edits/0002copy.jpg', 70);
        $this->jpeg('edits/0001copy.jpg', 640, 480, seed: 13);
        $this->jpeg('edits/0003copy.jpg', 200, 200, seed: 4);
        $edits = [...$arguments, 'paths' => [$this->dir.'/edits'], '--version-suffix' => 'copy'];

        $this->artisan('events:import-photos', [...$edits, '--dry-run' => true])
            ->expectsOutputToContain('(version of 0001.jpg '.$first->ulid.')')
            ->expectsOutputToContain('(version of 0002.jpg '.$second->ulid.')')
            ->expectsOutputToContain('no photo named 0003.jpg')
            ->assertExitCode(1);
        $this->assertSame(3, Media::query()->count());

        $this->artisan('events:import-photos', $edits)->expectsOutputToContain('no photo named 0003.jpg')->assertExitCode(1);
        $copies = Media::query()->whereIn('original_filename', ['0001copy.jpg', '0002copy.jpg'])->orderBy('original_filename')->get();
        $this->assertSame([$first->ulid, $second->ulid], $copies->pluck('photo_group_ulid')->all());
        $this->assertSame([ModerationStatus::Approved, ModerationStatus::Approved], $copies->pluck('moderation_status')->all());
        $this->assertFalse(Media::query()->where('original_filename', '0003copy.jpg')->exists());
    }

    public function test_named_edit_is_grouped_on_its_first_ready_write_even_with_automatic_approval_and_a_retry(): void
    {
        $this->admin->forceFill(['event_uploads_auto_approved' => true, 'email_verified_at' => now()])->save();
        $this->jpeg('frame.jpg', 640, 480, seed: 2);
        $args = ['event' => 'Ceremony', 'paths' => [$this->dir.'/frame.jpg'], '--as' => $this->admin->email];
        $this->artisan('events:import-photos', $args)->assertSuccessful();
        $original = Media::query()->sole();
        $this->jpeg('framecopy.jpg', 640, 480, seed: 13);
        $args = [...$args, 'paths' => [$this->dir.'/framecopy.jpg'], '--version-suffix' => 'copy'];
        $writes = [];
        Media::updated(function (Media $media) use (&$writes): void {
            if ($media->wasChanged('upload_status') && $media->isReady()) {
                $writes[] = $media->photo_group_ulid;
                if (count($writes) === 1) {
                    throw new \RuntimeException('interrupted completion');
                }
            }
        });
        $this->artisan('events:import-photos', $args)->expectsOutputToContain('interrupted completion')->assertExitCode(1);
        $this->assertSame(1, Media::query()->where('upload_status', 'ready')->count());
        $this->artisan('events:import-photos', $args)->assertSuccessful();
        $this->artisan('events:import-photos', $args)->assertSuccessful();
        $this->assertSame([$original->ulid, $original->ulid], $writes);
        $edit = Media::query()->where('original_filename', 'framecopy.jpg')->where('upload_status', 'ready')->sole();
        $this->assertSame(ModerationStatus::Approved, $edit->moderation_status);
        $this->assertSame($original->ulid, $edit->photo_group_ulid);
    }

    public function test_version_suffix_refuses_a_name_shared_by_two_photos(): void
    {
        $this->jpeg('a/0001.jpg', 640, 480, seed: 2);
        $this->jpeg('b/0001.jpg', 640, 480, seed: 9);
        $arguments = ['event' => 'Ceremony', 'paths' => [$this->dir.'/a', $this->dir.'/b'], '--as' => 'organizer@example.test'];
        $this->artisan('events:import-photos', $arguments)->assertExitCode(0);
        $this->assertSame(2, Media::query()->whereNull('photo_group_ulid')->count());
        $this->jpeg('c/0001copy.jpg', 640, 480, seed: 5);

        $this->artisan('events:import-photos', [...$arguments, 'paths' => [$this->dir.'/c'], '--version-suffix' => 'copy'])
            ->expectsOutputToContain('more than one photo named 0001.jpg')->assertExitCode(1);
        $this->assertSame(2, Media::query()->count());
    }

    public function test_a_re_run_with_approve_approves_photos_an_earlier_run_left_awaiting_review(): void
    {
        $this->jpeg('one.jpg', 200, 200);
        $arguments = ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'organizer@example.test'];
        $this->artisan('events:import-photos', $arguments)->assertExitCode(0);
        $this->assertSame(ModerationStatus::Pending, Media::query()->sole()->moderation_status);

        $this->artisan('events:import-photos', [...$arguments, '--approve' => true, '--dry-run' => true])->assertExitCode(0);
        $this->assertSame(ModerationStatus::Pending, Media::query()->sole()->moderation_status);

        $this->artisan('events:import-photos', [...$arguments, '--approve' => true])
            ->expectsOutputToContain('approved')->assertExitCode(0);
        $media = Media::query()->sole();
        $this->assertSame(ModerationStatus::Approved, $media->moderation_status);
        $this->assertSame($this->admin->id, $media->moderated_by_user_id);
        $this->assertNotNull($media->reviewed_object_key);
    }

    public function test_create_makes_the_event_once_and_dry_run_changes_nothing(): void
    {
        $this->jpeg('one.jpg', 200, 200);
        $arguments = ['event' => 'Getting ready', 'paths' => [$this->dir], '--as' => 'organizer@example.test'];

        $this->artisan('events:import-photos', $arguments)->expectsOutputToContain('Pass --create')->assertExitCode(1);
        $this->artisan('events:import-photos', [...$arguments, '--create' => true])->expectsOutputToContain('--timezone')->assertExitCode(1);
        $this->artisan('events:import-photos', [...$arguments, '--create' => true, '--timezone' => 'America/Denver', '--dry-run' => true])
            ->expectsOutputToContain('Would create Event')->assertExitCode(0);
        $this->assertFalse(Event::query()->where('name', 'Getting ready')->exists());
        $this->assertSame(0, Media::query()->count());
        Http::assertNothingSent();

        $this->artisan('events:import-photos', [...$arguments, '--create' => true, '--timezone' => 'America/Denver'])->assertExitCode(0);
        $created = Event::query()->where('name', 'Getting ready')->sole();
        $this->assertSame(['everyone', 'America/Denver', $this->admin->id], [$created->visibility->value, $created->timezone, $created->created_by]);
        $this->assertSame($created->id, Media::query()->sole()->event_id);
    }

    public function test_it_refuses_accounts_that_could_not_upload_or_approve(): void
    {
        $this->jpeg('one.jpg', 200, 200);
        User::factory()->approved()->create(['email' => 'guest@example.test']);
        $hidden = Event::create(['name' => 'Shower', 'visibility' => 'specific', 'timezone' => 'UTC']);

        $this->artisan('events:import-photos', ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'nobody@example.test'])->assertExitCode(1);
        $this->artisan('events:import-photos', ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'guest@example.test', '--approve' => true])
            ->expectsOutputToContain('administrator')->assertExitCode(1);
        $this->artisan('events:import-photos', ['event' => $hidden->ulid, 'paths' => [$this->dir], '--as' => 'guest@example.test'])
            ->expectsOutputToContain('cannot see')->assertExitCode(1);
        $this->assertSame(0, Media::query()->count());
    }

    public function test_the_import_is_not_held_to_the_events_capture_time_rule(): void
    {
        // An operator's tool: a photographer's camera clock may be off.
        $this->event->update(['starts_at' => '2026-12-05T16:00:00Z', 'ends_at' => '2026-12-06T06:00:00Z', 'capture_window_hours' => 0]);
        User::factory()->approved()->create(['email' => 'guest@example.test']);
        $this->jpeg('early.jpg', 200, 200, exif: ['taken' => '2026:10:03 13:09:33', 'offset' => '-07:00']);

        $this->artisan('events:import-photos', ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'guest@example.test'])->assertExitCode(0);

        $this->assertSame('2026-10-03 20:09:33', Media::query()->sole()->captured_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_a_failed_upload_is_reported_and_left_for_cleanup(): void
    {
        $this->jpeg('one.jpg', 200, 200);
        $this->storageDown = true;

        $this->artisan('events:import-photos', ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'organizer@example.test'])
            ->expectsOutputToContain('fail')->assertExitCode(1);

        Http::assertSentCount(3);
        $this->assertSame('pending', Media::query()->sole()->upload_status);
    }

    public function test_a_photo_larger_than_the_display_size_gets_an_upright_display_copy(): void
    {
        $this->jpeg('large.jpg', 3000, 1000, exif: ['orientation' => 6]);
        $this->jpeg('small.jpg', 300, 200, seed: 2);

        $this->artisan('events:import-photos', ['event' => 'Ceremony', 'paths' => [$this->dir], '--as' => 'organizer@example.test'])->assertExitCode(0);

        $large = Media::query()->where('original_filename', 'large.jpg')->sole();
        $display = getimagesizefromstring((string) Storage::disk('photos')->get((string) $large->display_key));
        $this->assertSame([683, 2048, IMAGETYPE_JPEG], [$display[0], $display[1], $display[2]]);
        $this->assertSame([683, 2048], [$large->display_width, $large->display_height]);
        // A small photo is shown as it is.
        $this->assertNull(Media::query()->where('original_filename', 'small.jpg')->sole()->display_key);
    }

    public function test_long_edge_is_checked_before_import(): void
    {
        $this->jpeg('wide.jpg', 16_385, 2);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported image dimensions');
        LocalPhoto::read($this->dir.'/wide.jpg', 'image/jpeg');
    }

    public function test_capture_time_matches_the_browser_client(): void
    {
        $this->assertSame('2026-10-03T13:09:33-07:00', LocalPhoto::captureTime('2026:10:03 13:09:33', '-07:00'));
        $this->assertSame('2026-10-03T13:09:33', LocalPhoto::captureTime('2026:10:03 13:09:33', 'local'));
        $this->assertNull(LocalPhoto::captureTime('    :  :     :  :  ', null));
    }

    /** @param array{orientation?: int, taken?: string, offset?: string, make?: string} $exif */
    private function jpeg(string $name, int $width, int $height, int $seed = 1, int $quality = 90, array $exif = []): void
    {
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; $y += 10) {
            for ($x = 0; $x < $width; $x += 10) {
                $shade = (int) ((sin($x / ($width / 3) * $seed) + cos($y / ($height / 2))) * 60 + 128);
                imagefilledrectangle($image, $x, $y, $x + 9, $y + 9, (int) imagecolorallocate($image, $shade, (int) ($shade * 0.8), 255 - $shade));
            }
        }
        ob_start();
        imagejpeg($image, null, $quality);
        $bytes = (string) ob_get_clean();
        if ($exif !== []) {
            $bytes = "\xFF\xD8".$this->app1($exif).substr($bytes, 2);
        }
        File::ensureDirectoryExists(dirname($this->dir.'/'.$name));
        file_put_contents($this->dir.'/'.$name, $bytes);
    }

    /**
     * A minimal little-endian EXIF segment: IFD0 with Make and Orientation,
     * and an Exif IFD with DateTimeOriginal and OffsetTimeOriginal.
     *
     * @param  array{orientation?: int, taken?: string, offset?: string, make?: string}  $exif
     */
    private function app1(array $exif): string
    {
        $entry = fn (int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count).str_pad($value, 4, "\0");
        $make = ($exif['make'] ?? 'Camera')."\0";
        $taken = ($exif['taken'] ?? '2026:01:01 00:00:00')."\0";
        $offset = ($exif['offset'] ?? '+00:00')."\0";
        $ifd0 = 8;
        $exifIfd = $ifd0 + 2 + 3 * 12 + 4;
        $data = $exifIfd + 2 + 2 * 12 + 4;
        $tiff = "II\x2A\x00".pack('V', $ifd0)
            .pack('v', 3)
            .$entry(0x010F, 2, strlen($make), pack('V', $data))
            .$entry(0x0112, 3, 1, pack('v', $exif['orientation'] ?? 1))
            .$entry(0x8769, 4, 1, pack('V', $exifIfd))
            .pack('V', 0)
            .pack('v', 2)
            .$entry(0x9003, 2, strlen($taken), pack('V', $data + strlen($make)))
            .$entry(0x9011, 2, strlen($offset), pack('V', $data + strlen($make) + strlen($taken)))
            .pack('V', 0)
            .$make.$taken.$offset;
        $payload = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
    }
}
