<?php

namespace Tests\Feature\Media;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class MediaDeleteCensusTest extends TestCase
{
    public function test_only_the_object_service_can_delete_media_keys(): void
    {
        $violations = [];
        foreach (File::allFiles(app_path()) as $file) {
            $path = $file->getRelativePathname();
            // The disk adapter implements the primitive. AppIcon only clears
            // the local generated branding directory. ErasableBackupBucket's one
            // delete is from the backup bucket, with a key typed in for one run.
            // VideoWorkerRecords' one delete is the transcoder's note that a
            // video failed, always below errors/ and never a media object.
            if (in_array($path, ['Services/FileStorageService.php', 'Services/Media/MediaObjectService.php'], true)) {
                continue;
            }
            $source = $file->getContents();
            if ($path === 'Services/Branding/AppIcon.php') {
                $source = str_replace("Storage::disk('local')->deleteDirectory(self::DIRECTORY)", '', $source);
            }
            if ($path === 'Services/Media/Backup/ErasableBackupBucket.php') {
                $source = str_replace('$this->client->deleteObject([\'Bucket\' => $this->bucket, \'Key\' => $key])', '', $source);
            }
            if ($path === 'Services/Media/VideoWorkerRecords.php') {
                $source = str_replace('$this->storage->deleteFile($this->disk(), $this->failureKey($sourceKey))', '', $source);
            }
            if (preg_match('/(?:->|(?<!File)::)\s*(?:deleteFile|deleteObjects?|deleteDirectory)\s*\(|Storage::[^;]+?->delete\s*\(|Storage::delete\s*\(|\$(?:disk|storage|filesystem)->delete\s*\(/s', $source)) {
                $violations[] = $path;
            }
        }
        $this->assertSame([], $violations, 'Route media object deletions through MediaObjectService.');
    }
}
