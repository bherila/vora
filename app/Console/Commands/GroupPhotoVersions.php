<?php

namespace App\Console\Commands;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\PhotoVersionGroups;
use App\Services\Media\ReviewedPhotoFingerprint;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Photos shared before versions grouped across uploaders have no version
 * group: each joins one here, oldest first, exactly as on approval
 * ({@see PhotoVersionGroups}). Idempotent and bounded per run; a photo that
 * already has a group is never changed.
 */
class GroupPhotoVersions extends Command
{
    protected $signature = 'media:group-photo-versions
        {--limit=1000 : Photos to group this run}';

    protected $description = 'Group shared photos from different uploaders that are versions of one another.';

    public function handle(PhotoVersionGroups $groups, ReviewedPhotoFingerprint $reader): int
    {
        $limit = min(1000, max(1, (int) $this->option('limit')));
        $grouped = 0;
        // Only photos assign() groups, so a run never stalls on the rest.
        Media::query()->whereNull('version_group_ulid')->where('type', MediaType::Photo->value)
            ->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/heic', 'image/heif'])->whereNotNull('user_id')
            ->where('upload_status', 'ready')->where('moderation_status', ModerationStatus::Approved->value)
            ->where(fn (Builder $shared) => $shared->where(fn (Builder $event) => $event->where('purpose', MediaPurpose::Event->value)->whereNotNull('event_id'))
                ->orWhere(fn (Builder $explore) => $explore->where('purpose', MediaPurpose::Gallery->value)
                    ->where('audience', Audience::Everyone->value)->where('discoverable', true)))
            ->where(fn (Builder $ready) => $ready->whereNotNull('version_sha256')->orWhereNotNull('reviewed_object_key'))
            ->where(fn (Builder $retry) => $retry->whereNotNull('version_sha256')->orWhereNull('version_attempted_at')->orWhere('version_attempted_at', '<', now()->subHour()))
            ->orderBy('version_attempted_at')->orderBy('id')->limit($limit)->get()
            ->each(function (Media $media) use ($groups, $reader, &$grouped): void {
                if ($media->version_sha256 === null) {
                    $reader->verify($media);
                    $media = $media->fresh();
                    if ($media === null) {
                        return;
                    }
                } else {
                    $groups->assign($media);
                }
                $grouped += $media->version_group_ulid === null ? 0 : 1;
            });
        $this->info("Grouped {$grouped} photo(s).");

        return self::SUCCESS;
    }
}
