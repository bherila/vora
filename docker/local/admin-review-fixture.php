<?php

use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaService;
use App\Services\Media\TranscodeExclusionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('staging') || env('LOCAL_STAGING_ENABLED') !== '1'
    || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== '/var/lib/vora-staging/database.sqlite') {
    throw new RuntimeException('Review acceptance only uses dedicated disposable staging SQLite.');
}

$mode = $argv[1] ?? '';
if ($mode === 'inspect') {
    $media = Media::findOrFail((int) ($argv[2] ?? 0));
    if (! str_starts_with((string) $media->title, 'Review acceptance ')) {
        throw new RuntimeException('Only this acceptance fixture may be inspected.');
    }
    $marker = app(TranscodeExclusionService::class)->markerKey($media);
    $mappingKey = 'mappings/'.$media->object_key.'.json';
    echo json_encode([
        'rejected' => $media->isRejected(),
        'excluded' => $media->processing_excluded_at !== null,
        'original_exists' => Storage::disk($media->disk)->exists($media->object_key),
        'marker_exists' => $marker !== null && Storage::disk($media->disk)->exists($marker),
        'mapping_exists' => Storage::disk('hls')->exists($mappingKey),
    ], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}
if ($mode === 'cleanup' && preg_match('/^\d{13}$/', $argv[2] ?? '')) {
    $prefix = 'Review acceptance '.$argv[2];
    Media::where('title', 'like', $prefix.'%')->eachById(function (Media $media): void {
        app(MediaService::class)->delete($media);
    });
    echo json_encode(['remaining' => Media::where('title', 'like', $prefix.'%')->count()], JSON_THROW_ON_ERROR)."\n";
    exit(0);
}
if ($mode !== 'seed' || ! preg_match('/^\d{13}$/', $argv[2] ?? '')) {
    throw new RuntimeException('Use seed with a disposable run timestamp, or inspect with its media ID.');
}
$prefix = 'Review acceptance '.$argv[2];
if (Media::where('title', 'like', $prefix.'%')->exists()) {
    throw new RuntimeException('This acceptance run already exists.');
}
$owner = User::where('email', 'uploader@staging.invalid')->firstOrFail();
$admin = User::where('email', 'admin@staging.invalid')->firstOrFail();
$create = function (string $type, string $title) use ($owner): Media {
    $extension = $type === 'photo' ? 'png' : 'mp4';
    $mime = $type === 'photo' ? 'image/png' : 'video/mp4';
    $disk = $type === 'photo' ? 'photos' : 's3';
    $bytes = file_get_contents('/tmp/review-acceptance.'.$extension);
    $ulid = (string) Str::ulid();
    $key = 'uploads/'.$owner->id.'/'.$ulid.'.'.$extension;
    if (! Storage::disk($disk)->put($key, $bytes, ['ContentType' => $mime])) {
        throw new RuntimeException('Could not store disposable acceptance media.');
    }
    $media = new Media;
    $media->forceFill([
        'user_id' => $owner->id, 'ulid' => $ulid, 'type' => $type, 'purpose' => 'gallery',
        'disk' => $disk, 'object_key' => $key, 'original_filename' => 'review-acceptance.'.$extension,
        'mime_type' => $mime, 'size_bytes' => strlen($bytes), 'title' => $title,
        'upload_status' => 'ready', 'audience' => 'everyone', 'discoverable' => false,
        'moderation_status' => 'pending',
    ])->save();

    return $media;
};
$photos = [];
foreach (range(1, 25) as $index) {
    $photos[] = $create('photo', $prefix.' photo '.$index)->id;
}
$control = $create('video', $prefix.' approved control');
if (! app(MediaModerationService::class)->approve($control, $admin)) {
    throw new RuntimeException('Could not approve the disposable control.');
}
$video = $create('video', $prefix.' pending video');
// A video enters the review queue once its review copy exists.
if (! app(MediaModerationService::class)->prepareForReviewById($video->id)) {
    throw new RuntimeException('Could not prepare the disposable pending video for review.');
}
echo json_encode(['photos' => $photos, 'video' => $video->id, 'ulid' => $video->ulid,
    'control' => $control->id, 'control_ulid' => $control->ulid], JSON_THROW_ON_ERROR)."\n";
