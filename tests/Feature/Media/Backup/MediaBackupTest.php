<?php

namespace Tests\Feature\Media\Backup;

use App\Models\Event as EventModel;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\Media\Backup\BackupBucket;
use App\Services\Media\Backup\BackupException;
use App\Services\Media\Backup\BackupLayout;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

final class MediaBackupTest extends TestCase
{
    use RefreshDatabase;

    private InMemoryS3 $photos;

    private InMemoryS3 $videos;

    private InMemoryS3 $backup;

    /** @var list<string> */
    private array $alerts = [];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->photos = new InMemoryS3;
        $this->videos = new InMemoryS3;
        $this->backup = new InMemoryS3;
        $access = ['key' => 'site-key', 'secret' => 'test', 'region' => 'auto'];
        config([
            'filesystems.disks.photos' => [...config('filesystems.disks.photos'), ...$access, 'bucket' => 'photos', 'endpoint' => 'https://source.example.test', 'handler' => $this->photos],
            'filesystems.disks.s3' => [...config('filesystems.disks.s3'), ...$access, 'bucket' => 'videos', 'endpoint' => 'https://source.example.test', 'handler' => $this->videos],
            'filesystems.disks.hls.bucket' => 'streams',
            'filesystems.disks.media_backup' => [...config('filesystems.disks.media_backup'), ...$access, 'bucket' => 'second-copy', 'endpoint' => 'https://backup.example.test', 'handler' => $this->backup],
            'media.backup.enabled' => true,
            'logging.default' => 'null',
        ]);
        Event::listen(function (MessageLogged $log): void {
            $this->logged[] = $log->message.json_encode($log->context);
            if ($log->level === 'critical') {
                $this->alerts[] = $log->message;
            }
        });
    }

    /** @param array<string, mixed> $parameters */
    private function command(string $name, array $parameters = []): PendingCommand
    {
        $command = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function backUp(): void
    {
        $this->command('media:backup')->assertSuccessful()->run();
    }

    /** @param array<string, mixed> $attributes */
    private function photo(string $content = 'photo', array $attributes = []): Media
    {
        $photo = Media::factory()->create(['object_key' => 'uploads/'.Str::ulid().'.jpg', ...$attributes]);
        $this->photos->put($photo->object_key, $content, 'image/jpeg');

        return $photo;
    }

    /** A video the browser uploaded in two parts, and that is copied in two. */
    private function video(): Media
    {
        $video = Media::factory()->video()->create();
        $parts = [random_bytes(BackupBucket::PART_BYTES), random_bytes(1000)];
        $this->videos->put($video->object_key, implode('', $parts), 'video/mp4', InMemoryS3::multipartEtag($parts));

        return $video;
    }

    private function copyOf(string $disk, string $key): string
    {
        $object = ($disk === 's3' ? $this->videos : $this->photos)->objects[$key];

        return BackupLayout::media($disk, $key, BackupLayout::copyId($object['etag'], strlen($object['body'])));
    }

    /** The site's own record that a file was permanently deleted. */
    private function retire(Media $media, int $daysAgo): void
    {
        $object = MediaObject::query()->findOrFail($media->original_object_id);
        $media->forceDelete();
        unset($this->photos->objects[$object->key]);
        DB::table('media_objects')->where('id', $object->id)->update(['delete_after' => null, 'retired_at' => now()->subDays($daysAgo)]);
    }

    /** @return list<array<string, mixed>> */
    private function newestList(): array
    {
        $names = $this->backup->keys('lists/');
        $lines = explode("\n", trim((string) gzdecode($this->backup->objects[$names[count($names) - 1]]['body'])));

        return array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_filter($lines));
    }

    public function test_a_run_copies_every_stored_file_of_finished_uploads(): void
    {
        $photo = $this->photo('photo', ['thumbnail_key' => 'uploads/thumbnails/a.jpg', 'display_key' => 'uploads/displays/a.jpg', 'reviewed_object_key' => 'uploads/reviewed/a.jpg']);
        foreach (['uploads/thumbnails/a.jpg', 'uploads/displays/a.jpg', 'uploads/reviewed/a.jpg'] as $key) {
            $this->photos->put($key, $key, 'image/jpeg');
        }
        $video = $this->video();
        $pending = $this->photo('half done', ['upload_status' => 'pending']);
        $this->photos->put('uploads/unknown.jpg', 'no upload uses this');

        $this->command('media:backup')->expectsOutputToContain('Copied 5 file(s)')->assertSuccessful()->run();

        foreach ([['photos', $photo->object_key], ['photos', 'uploads/thumbnails/a.jpg'], ['photos', 'uploads/displays/a.jpg'], ['photos', 'uploads/reviewed/a.jpg'], ['s3', $video->object_key]] as [$disk, $key]) {
            $original = ($disk === 's3' ? $this->videos : $this->photos)->objects[$key];
            $copy = $this->backup->objects[$this->copyOf($disk, $key)];
            $this->assertSame([$original['body'], $original['type']], [$copy['body'], $copy['type']]);
        }
        $this->assertCount(5, $this->backup->keys('media/'));
        $this->assertCount(5, $this->backup->keys('receipts/'));
        $this->assertStringNotContainsString($pending->object_key, implode(' ', $this->backup->keys()));
        $this->assertSame([], [...$this->photos->written(), ...$this->videos->written(), ...$this->backup->uploads, ...$this->alerts]);
        $this->command('media:backup-check')->expectsOutputToContain('The last complete backup was at')->assertSuccessful()->run();
    }

    public function test_a_second_run_copies_nothing_again_and_needs_no_delete_right(): void
    {
        $this->photo();
        $this->video();
        $this->backUp();
        $written = $this->backup->written();

        $this->command('media:backup')->expectsOutputToContain('Copied 0 file(s) (0 B); 2 already backed up')->assertSuccessful()->run();

        $this->assertSame($written, $this->backup->written());
        $operations = array_values(array_unique(array_column($this->backup->calls, 0)));
        sort($operations);
        $this->assertSame(['CompleteMultipartUpload', 'CreateMultipartUpload', 'HeadObject', 'ListObjectsV2', 'PutObject', 'UploadPart'], $operations);
    }

    public function test_deleted_items_an_administrator_can_recover_are_still_backed_up(): void
    {
        $photo = $this->photo();
        $photo->delete();

        $this->backUp();

        $this->assertSame([$this->copyOf('photos', $photo->object_key)], $this->backup->keys('media/'));
    }

    public function test_deleting_or_replacing_an_original_leaves_the_earlier_copy(): void
    {
        $deleted = $this->photo('deleted later');
        $replaced = $this->photo('first');
        $this->backUp();
        $before = $this->backup->objects;

        $this->retire($deleted, 0);
        $this->photos->put($replaced->object_key, 'other');
        $this->backUp();

        foreach ($before as $key => $object) {
            $this->assertSame($object, $this->backup->objects[$key], $key);
        }
        $this->assertCount(2, $this->backup->keys("media/photos/{$replaced->object_key}/"));
    }

    public function test_a_run_stops_at_its_time_limit_and_the_next_one_continues(): void
    {
        $this->photo('smallest');
        $this->photo('the second smallest');
        $this->photo('and this is the largest of the three');

        $this->command('media:backup', ['--minutes' => 0])->expectsOutputToContain('2 still to copy')->assertSuccessful()->run();
        $this->assertSame('smallest', $this->backup->objects[$this->backup->keys('media/')[0]]['body']);
        // Unfinished is not a success: the overdue check keeps counting.
        $this->command('media:backup-check')->expectsOutputToContain('No backup has completed yet.')->assertSuccessful()->run();

        $this->command('media:backup', ['--minutes' => 0])->assertSuccessful()->run();
        $this->command('media:backup', ['--minutes' => 0])->assertSuccessful()->run();
        $this->assertCount(3, $this->backup->keys('media/'));
        $this->command('media:backup-check')->expectsOutputToContain('The last complete backup was at')->assertSuccessful()->run();
    }

    public function test_damaged_content_is_never_stored_and_the_rest_still_is(): void
    {
        $bad = $this->photo('damaged');
        $this->photos->objects[$bad->object_key]['etag'] = md5('what the guest uploaded');
        $good = $this->photo('a good photo, larger than the bad one');

        $this->command('media:backup')->expectsOutputToContain('does not match its checksum')->assertFailed()->run();

        $this->assertSame([$this->copyOf('photos', $good->object_key)], $this->backup->keys('media/'));
        $this->assertCount(1, $this->alerts);
        $this->assertStringContainsString($bad->object_key, $this->alerts[0]);
    }

    public function test_a_download_that_ends_early_never_becomes_a_copy(): void
    {
        foreach ([100, BackupBucket::PART_BYTES + 100] as $size) {
            try {
                BackupBucket::open('media_backup')->write('media/cut-off', Utils::streamFor(str_repeat('x', $size - 1)), $size, 'video/mp4');
                $this->fail('A short read was accepted.');
            } catch (BackupException $e) {
                $this->assertStringContainsString('before the end of the file', $e->getMessage());
            }
        }

        $this->assertSame([[], []], [$this->backup->objects, $this->backup->uploads]);
    }

    public function test_an_unverified_or_lost_copy_is_made_again(): void
    {
        $photo = $this->photo();
        // The run dies between storing the file and its receipt.
        $this->backup->intercept = fn (string $operation, string $key): ?string => $operation === 'PutObject' && str_starts_with($key, 'receipts/') ? 'AccessDenied' : null;
        $this->command('media:backup')->assertFailed()->run();
        $this->backup->intercept = null;
        $this->command('media:backup')->expectsOutputToContain('Copied 1 file(s)')->assertSuccessful()->run();

        unset($this->backup->objects[$this->copyOf('photos', $photo->object_key)]);
        $this->command('media:backup')->expectsOutputToContain('Copied 1 file(s)')->assertSuccessful()->run();
        $this->assertCount(1, $this->backup->keys('media/'));
    }

    public function test_an_original_replaced_or_deleted_during_the_run_is_not_a_failure(): void
    {
        $photo = $this->photo('listed');
        $this->photos->intercept = function (string $operation, string $key, InMemoryS3 $bucket): null {
            if ($operation === 'GetObject') {
                $bucket->put($key, 'changed');
            }

            return null;
        };
        $this->command('media:backup')->expectsOutputToContain('1 still to copy')->assertSuccessful()->run();
        $this->assertSame([], $this->backup->keys('media/'));

        // It counts towards the time limit like any other file.
        $this->photos->put($photo->object_key, 'listed');
        $other = $this->photo('larger than the changed one');
        $this->photos->calls = [];
        $this->command('media:backup', ['--minutes' => 0])->expectsOutputToContain('2 still to copy')->assertSuccessful()->run();
        $this->assertNotContains(['GetObject', $other->object_key], $this->photos->calls);
        $this->photos->intercept = null;
        $other->forceDelete();

        $this->photos->intercept = function (string $operation, string $key, InMemoryS3 $bucket): null {
            if ($operation === 'GetObject') {
                unset($bucket->objects[$key]);
            }

            return null;
        };
        $this->command('media:backup')->expectsOutputToContain('0 still to copy')->assertSuccessful()->run();
        $this->assertSame([], $this->backup->keys("media/photos/{$photo->object_key}"));
    }

    public function test_files_missing_from_storage_are_alerted_once_a_day(): void
    {
        $lost = $this->photo('lost');
        $this->photo('kept');
        $this->backUp();
        unset($this->photos->objects[$lost->object_key]);

        $this->command('media:backup')->expectsOutputToContain('1 missing from storage')->assertSuccessful()->run();
        $this->backUp();
        $this->assertCount(1, $this->alerts);
        $this->assertStringContainsString('1 file(s) of finished uploads are not in storage', $this->alerts[0]);

        $this->travel(25)->hours();
        $this->backUp();
        $this->assertCount(2, $this->alerts);
    }

    public function test_a_file_deleted_while_storage_is_being_listed_is_not_missing(): void
    {
        $photo = $this->photo();
        $this->photos->intercept = function (string $operation) use ($photo): null {
            if ($operation === 'ListObjectsV2' && $photo->exists) {
                $this->photos->intercept = null;
                $this->retire($photo, 0);
            }

            return null;
        };

        $this->command('media:backup')->expectsOutputToContain('0 missing from storage')->assertSuccessful()->run();
        $this->assertSame([], $this->alerts);
    }

    public function test_an_emptied_database_fails_the_run_and_loses_nothing(): void
    {
        $this->photo();
        $this->backUp();
        $before = $this->backup->keys('media/');
        $list = $this->newestList();
        DB::table('media')->delete();
        $this->travel(25)->hours();

        $this->command('media:backup')->expectsOutputToContain('The database lists no uploads')->assertFailed()->run();
        $this->assertSame($list, $this->newestList(), 'The newest list still says what the files are.');
        $this->command('media:backup-purge')->expectsOutputToContain('0 file(s) in the backup were permanently deleted here')->assertSuccessful()->run();
        $this->assertSame($before, $this->backup->keys('media/'));
    }

    public function test_a_site_whose_uploads_were_all_deleted_still_completes_and_can_be_purged(): void
    {
        $photo = $this->photo();
        $lost = $this->photo('its record is lost');
        $this->backUp();
        $this->retire($photo, 31);
        $this->travel(27)->hours();

        $object = $lost->original_object_id;
        DB::table('media')->delete();
        $this->command('media:backup')->expectsOutputToContain('1 file(s) that were never deleted here')->assertFailed()->run();

        // Deleted, with the file itself still waiting to go.
        DB::table('media_objects')->where('id', $object)->update(['delete_after' => now()->addHour()]);
        $this->backUp();
        $this->backup->mayDelete = ['eraser'];
        $this->purge('eraser')->expectsOutputToContain('Deleted the backup copies of 1 file(s).')->assertSuccessful()->run();
        $this->assertSame([$this->copyOf('photos', $lost->object_key)], $this->backup->keys('media/'));
    }

    public function test_files_that_keep_failing_do_not_hold_up_the_others(): void
    {
        $bad = [];
        foreach (range(1, 7) as $size) {
            $photo = $this->photo(str_repeat('x', $size));
            $this->photos->objects[$photo->object_key]['etag'] = md5("damaged {$size}");
            $bad[] = $photo->object_key;
        }
        $good = $this->photo('larger than all of the bad ones');

        // The first run gives up on the five smallest. The next starts with the rest.
        $this->command('media:backup')->assertFailed()->run();
        $this->assertSame([], $this->backup->keys('media/'));
        $this->travel(1)->hours();
        $this->command('media:backup')->expectsOutputToContain('Copied 1 file(s)')->assertFailed()->run();
        $this->assertSame([$this->copyOf('photos', $good->object_key)], $this->backup->keys('media/'));

        // A new file goes ahead of all that failed before, whatever its size.
        $this->travel(1)->hours();
        $this->photos->calls = [];
        $new = $this->photo('new, and the largest file of them all');
        $this->command('media:backup')->assertFailed()->run();
        $reads = array_values(array_column(array_filter($this->photos->calls, fn (array $call): bool => $call[0] === 'GetObject'), 1));
        $this->assertSame($new->object_key, $reads[0]);
        $this->assertCount(6, $reads);

        // Mended files are copied, and nothing is remembered about them.
        foreach ($bad as $key) {
            $this->photos->put($key, 'mended '.$key);
        }
        $this->backUp();
        $this->assertSame('{}', Storage::disk('local')->get('media-backup/failed-files'));
    }

    public function test_the_list_says_what_each_file_is(): void
    {
        $user = User::factory()->create(['name' => 'Example Guest', 'display_name' => null, 'email' => 'guest@example.test']);
        $event = EventModel::create(['name' => 'Example Event', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $photo = $this->photo('photo', ['user_id' => $user->id, 'event_id' => $event->id, 'original_filename' => 'IMG_1.jpg']);
        $this->backUp();
        $this->backUp();
        $this->assertCount(1, $this->backup->keys('lists/'), 'An unchanged list is not written again.');

        [$row] = $this->newestList();
        $this->assertSame([$photo->ulid, 'IMG_1.jpg'], [$row['ulid'], $row['original_filename']]);
        $this->assertSame(['id' => $user->id, 'name' => 'Example Guest', 'email' => 'guest@example.test'], $row['uploader']);
        $this->assertSame(['ulid' => $event->ulid, 'name' => 'Example Event'], $row['event']);
        $this->assertSame(['original' => ['disk' => 'photos', 'key' => $photo->object_key]], $row['files']);

        $this->travel(1)->hours();
        $this->photo('another');
        $this->backUp();
        $this->assertCount(2, $this->newestList());
        $this->travel(25)->hours();
        $this->backUp();
        $this->assertCount(3, $this->backup->keys('lists/'), 'A list is written at least daily.');
        $this->assertSame([], $this->alerts);

        $this->travel(98)->days();
        $this->backUp();
        $this->assertStringContainsString('older than 90 days', $this->alerts[0]);
    }

    public function test_an_overdue_backup_is_alerted_and_does_not_fail_the_health_check(): void
    {
        $this->photo();
        $this->command('media:backup-check')->assertSuccessful()->run();
        $this->travel(27)->hours();

        $this->command('media:backup-check')->expectsOutputToContain('No media backup has completed in the 26 hours since it was turned on')->assertFailed()->run();
        $this->assertCount(1, $this->alerts);
        // Deployments check /up, so it must not depend on the backup.
        $this->get('/up')->assertOk();

        $this->backUp();
        $this->command('media:backup-check')->assertSuccessful()->run();
        $this->travel(27)->hours();
        $this->command('media:backup-check')->assertFailed()->run();
        $this->assertCount(2, $this->alerts, 'A solved problem alerts at once when it returns.');
    }

    public function test_it_is_off_and_scheduled_only_when_turned_on(): void
    {
        $scheduled = fn (): array => array_values(array_filter(array_map(
            fn ($event): ?string => preg_match('/media:backup(-check)?\b/', (string) $event->command, $match) === 1 && $event->filtersPass($this->app) ? $match[0] : null,
            $this->app->make(Schedule::class)->events(),
        )));
        $this->assertSame(['media:backup', 'media:backup-check'], $scheduled());

        config(['media.backup.enabled' => false]);
        $this->assertSame([], $scheduled());
        $this->photo();
        $this->command('media:backup')->expectsOutputToContain('The media backup is off')->assertFailed()->run();
        $this->assertSame([], $this->backup->calls);
    }

    public function test_unusable_settings_are_refused_before_anything_is_written(): void
    {
        $this->photo();
        foreach (['photos', 'VIDEOS', 'streams', ''] as $bucket) {
            config(['filesystems.disks.media_backup.bucket' => $bucket]);
            $this->command('media:backup')->expectsOutputToContain('MEDIA_BACKUP_BUCKET')->assertFailed()->run();
        }
        $this->assertSame([], $this->backup->calls);
    }

    public function test_only_one_run_goes_at_a_time(): void
    {
        $this->photo();
        $lock = Cache::lock('media.backup', 60);
        $lock->get();
        $this->command('media:backup')->expectsOutputToContain('Another backup run is still going')->assertSuccessful()->run();
        $this->assertSame([], $this->backup->calls);
        $lock->release();
    }

    public function test_alerts_carry_no_personal_data(): void
    {
        $user = User::factory()->create(['name' => 'Example Guest', 'email' => 'guest@example.test']);
        $this->photo('photo', ['user_id' => $user->id, 'original_filename' => 'secret-name.jpg']);
        $this->backup->intercept = fn (): string => 'AccessDenied';
        $this->command('media:backup')->assertFailed()->run();

        $logged = implode("\n", $this->logged);
        foreach (['Example Guest', 'guest@example.test', 'secret-name', 'backup.example.test'] as $private) {
            $this->assertStringNotContainsString($private, $logged);
        }
        $this->assertStringNotContainsString('guest@example.test', BackupException::describe(new QueryException('sqlite', 'select ?', ['guest@example.test'], new \Exception('guest@example.test'))));
    }

    public function test_lost_files_are_restored_and_nothing_is_ever_replaced(): void
    {
        $photo = $this->photo('photo');
        $video = $this->video();
        $neverCopied = $this->photo('never copied');
        unset($this->photos->objects[$neverCopied->object_key]);
        $this->backUp();
        $originals = [$this->photos->objects, $this->videos->objects];
        unset($this->photos->objects[$photo->object_key], $this->videos->objects[$video->object_key]);

        $this->command('media:backup-restore', ['what' => 'missing'])->expectsOutputToContain('Would restore 2 missing file(s)')->assertFailed()->run();
        $this->assertSame([], [...$this->photos->written(), ...$this->videos->written()]);
        $this->command('media:backup-restore', ['what' => 'missing', '--apply' => true])
            ->expectsOutputToContain("photos/{$neverCopied->object_key} is not in the backup.")
            ->expectsOutputToContain('Restored 2 missing file(s)')->assertFailed()->run();

        $this->assertSame($originals[0][$photo->object_key], $this->photos->objects[$photo->object_key]);
        $this->assertSame($originals[1][$video->object_key]['body'], $this->videos->objects[$video->object_key]['body']);

        $written = $this->photos->written();
        $this->command('media:backup-restore', ['what' => 'file', '--disk' => 'photos', '--key' => $photo->object_key, '--apply' => true])
            ->expectsOutputToContain('already exists in storage')->assertFailed()->run();
        $this->assertSame($written, $this->photos->written());
        $this->command('media:backup-restore', ['what' => 'file', '--disk' => 'photos', '--key' => $photo->object_key, '--as' => 'restore-test/a.jpg', '--apply' => true])->assertSuccessful()->run();
        $this->assertSame('photo', $this->photos->objects['restore-test/a.jpg']['body']);
    }

    public function test_a_file_that_appears_during_a_restore_is_not_replaced(): void
    {
        $photo = $this->photo('photo');
        $video = $this->video();
        $this->backUp();
        foreach ([['photos', $this->photos, $photo->object_key, 'PutObject'], ['s3', $this->videos, $video->object_key, 'CompleteMultipartUpload']] as [$disk, $bucket, $key, $commit]) {
            // Written after every check, just before the restored object is committed.
            unset($bucket->objects[$key]);
            $bucket->intercept = function (string $operation, string $written, InMemoryS3 $bucket) use ($commit): null {
                if ($operation === $commit) {
                    $bucket->put($written, 'someone else');
                }

                return null;
            };
            $this->command('media:backup-restore', ['what' => 'file', '--disk' => $disk, '--key' => $key, '--apply' => true])
                ->expectsOutputToContain('already exists in storage')->assertFailed()->run();
            $this->assertSame('someone else', $bucket->objects[$key]['body']);
            $this->assertSame([], $bucket->uploads);

            // A provider without the condition still restores, and is asked
            // once more (the third look) when the transfer is over.
            unset($bucket->objects[$key]);
            $bucket->refusesConditions = true;
            $bucket->intercept = null;
            $this->command('media:backup-restore', ['what' => 'file', '--disk' => $disk, '--key' => $key, '--apply' => true])->assertSuccessful()->run();
            $heads = 0;
            unset($bucket->objects[$key]);
            $bucket->intercept = function (string $operation, string $read, InMemoryS3 $bucket) use (&$heads): null {
                if ($operation === 'HeadObject' && ++$heads === 3) {
                    $bucket->put($read, 'someone else');
                }

                return null;
            };
            $this->command('media:backup-restore', ['what' => 'file', '--disk' => $disk, '--key' => $key, '--apply' => true])
                ->expectsOutputToContain('already exists in storage')->assertFailed()->run();
            $this->assertSame('someone else', $bucket->objects[$key]['body']);
        }
    }

    public function test_a_file_deleted_for_good_during_its_restore_stays_deleted(): void
    {
        foreach ([[$this->photo('photo'), $this->photos, 'photos'], [$this->video(), $this->videos, 's3']] as [$media, $bucket, $disk]) {
            $this->backUp();
            unset($bucket->objects[$media->object_key]);
            $this->backup->intercept = function (string $operation, string $key) use ($media): null {
                if ($operation === 'GetObject' && str_starts_with($key, 'media/')) {
                    DB::table('media_objects')->where('id', $media->original_object_id)->update(['retired_at' => now()]);
                }

                return null;
            };

            $this->command('media:backup-restore', ['what' => 'file', '--disk' => $disk, '--key' => $media->object_key, '--apply' => true])
                ->expectsOutputToContain('was permanently deleted on this site')->assertFailed()->run();
            $this->assertSame([[], []], [$bucket->objects, $bucket->uploads]);
            $this->backup->intercept = null;
            $media->forceDelete();
        }
    }

    public function test_a_damaged_copy_is_not_restored(): void
    {
        $photo = $this->photo('photo');
        $this->backUp();
        $this->backup->objects[$this->copyOf('photos', $photo->object_key)]['body'] = 'PHOTO';
        unset($this->photos->objects[$photo->object_key]);

        $this->command('media:backup-restore', ['what' => 'missing', '--apply' => true])->expectsOutputToContain('does not match its checksum')->assertFailed()->run();
        $this->assertSame([], $this->photos->objects);
    }

    public function test_a_copy_that_is_not_the_file_the_site_verified_is_not_restored(): void
    {
        $photo = $this->photo('photo');
        $this->backUp();
        unset($this->photos->objects[$photo->object_key]);
        $restore = fn (): PendingCommand => $this->command('media:backup-restore', ['what' => 'missing', '--apply' => true]);

        DB::table('media_objects')->where('id', $photo->original_object_id)->update(['sha256' => hash('sha256', 'another')]);
        $restore()->expectsOutputToContain('is not the file this site verified')->assertFailed()->run();
        $this->assertSame([], $this->photos->objects);

        DB::table('media_objects')->where('id', $photo->original_object_id)->update(['sha256' => hash('sha256', 'photo')]);
        $restore()->assertSuccessful()->run();
        $this->assertSame('photo', $this->photos->objects[$photo->object_key]['body']);
    }

    public function test_a_permanently_deleted_file_is_not_restored_to_its_own_name(): void
    {
        $photo = $this->photo('photo');
        $this->backUp();
        $this->retire($photo, 1);

        $this->command('media:backup-restore', ['what' => 'missing', '--apply' => true])->expectsOutputToContain('Restored 0 missing file(s)')->assertSuccessful()->run();
        $this->command('media:backup-restore', ['what' => 'file', '--disk' => 'photos', '--key' => $photo->object_key, '--apply' => true])
            ->expectsOutputToContain('was permanently deleted on this site')->assertFailed()->run();
        $this->assertSame([], $this->photos->objects);
    }

    public function test_a_purge_removes_only_copies_of_files_deleted_long_enough_ago(): void
    {
        $old = $this->photo('deleted long ago');
        $recent = $this->photo('deleted recently');
        $lost = $this->photo('lost, not deleted');
        $kept = $this->photo('kept');
        $this->backUp();
        $keep = [$this->copyOf('photos', $recent->object_key), $this->copyOf('photos', $lost->object_key), $this->copyOf('photos', $kept->object_key)];
        sort($keep);
        $this->retire($old, 31);
        $this->retire($recent, 29);
        unset($this->photos->objects[$lost->object_key]);

        $this->command('media:backup-purge')->expectsOutputToContain('1 file(s) in the backup')->expectsOutputToContain('Dry run')->assertSuccessful()->run();
        $this->assertCount(4, $this->backup->keys('media/'));

        // The site's own key cannot do it.
        $this->photos->calls = [];
        $this->purge('site-key')->expectsOutputToContain('DeleteObject failed: AccessDenied')->assertFailed()->run();
        $this->assertCount(4, $this->backup->keys('media/'));

        $this->backup->mayDelete = ['eraser'];
        $this->purge('eraser')->expectsOutputToContain('Deleted the backup copies of 1 file(s).')->assertSuccessful()->run();
        $this->assertSame($keep, $this->backup->keys('media/'));
        $this->assertCount(3, $this->backup->keys('receipts/'));
        $this->assertSame(['ListObjectsV2'], array_values(array_unique(array_column($this->photos->calls, 0))), 'A purge only looks at the originals.');
        $this->assertStringNotContainsString('typed-secret', implode("\n", $this->logged));
    }

    public function test_a_purge_refuses_while_a_replacement_is_lost_and_was_never_backed_up(): void
    {
        $this->photos->mayDelete = ['site-key'];
        $this->backup->mayDelete = ['eraser'];
        $photo = $this->photo('photo');
        $this->backUp();
        [$oldKey, $oldObject, $newKey] = [$photo->object_key, $photo->original_object_id, 'uploads/moved.jpg'];

        // The site moves it to a new key, which is lost before the next run.
        $photo->update(['object_key' => $newKey]);
        $this->assertSame([], $this->photos->objects);
        DB::table('media_objects')->where('id', $oldObject)->update(['retired_at' => now()->subDays(31)]);
        $this->command('media:backup')->expectsOutputToContain('1 missing from storage')->assertSuccessful()->run();

        $this->command('media:backup-purge', ['--apply' => true])->expectsOutputToContain('1 file(s) of finished uploads are in neither storage nor the backup')->assertFailed()->run();
        $this->assertCount(1, $this->backup->keys('media/'));

        // Nor when the file is lost while the command waits for the key.
        $this->photos->put($newKey, 'moved');
        $asked = 0;
        $this->photos->intercept = function (string $operation, string $key, InMemoryS3 $bucket) use (&$asked, $newKey): null {
            if ($operation === 'ListObjectsV2' && ++$asked === 2) {
                unset($bucket->objects[$newKey]);
            }

            return null;
        };
        $this->purge('eraser')->expectsOutputToContain('1 file(s) of finished uploads are in neither storage nor the backup')->assertFailed()->run();
        $this->photos->intercept = null;
        $this->assertCount(1, $this->backup->keys('media/'));

        // The old copy can take its place. Once that is backed up, the purge goes ahead.
        $this->command('media:backup-restore', ['what' => 'file', '--disk' => 'photos', '--key' => $oldKey, '--as' => $newKey, '--apply' => true])->assertSuccessful()->run();
        $this->backUp();
        $this->purge('eraser')->expectsOutputToContain('Deleted the backup copies of 1 file(s).')->assertSuccessful()->run();
        $this->assertSame([$this->copyOf('photos', $newKey)], $this->backup->keys('media/'));
    }

    public function test_a_purge_refuses_a_short_wait_or_an_overdue_backup(): void
    {
        $this->backup->mayDelete = ['eraser'];
        $photo = $this->photo();
        $this->backUp();
        $this->retire($photo, 60);

        foreach (['6', '-1', '0', 'x'] as $days) {
            $this->command('media:backup-purge', ['--older-than' => $days, '--apply' => true])->expectsOutputToContain('--older-than must be')->assertFailed()->run();
        }
        $this->travel(27)->hours();
        $this->command('media:backup-purge', ['--apply' => true])->expectsOutputToContain('No complete backup has finished recently')->assertFailed()->run();
        $this->assertCount(1, $this->backup->keys('media/'));
    }

    private function purge(string $accessKeyId): PendingCommand
    {
        return $this->command('media:backup-purge', ['--apply' => true])
            ->expectsQuestion('Access key ID', $accessKeyId)
            ->expectsQuestion('Secret access key', 'typed-secret')
            ->expectsConfirmation('Delete the backup copies of 1 file(s)?', 'yes');
    }
}
