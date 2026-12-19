<?php

namespace App\Console\Commands;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\ChatMessage;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PurgeUnattachedChatUploads extends Command
{
    protected $signature = 'chat:purge-unattached {--apply : Permanently remove eligible uploads}';

    protected $description = 'Count or remove chat uploads left unattached for at least 24 hours';

    public function handle(MediaService $mediaService): int
    {
        $apply = $this->option('apply');
        $count = 0;
        // Chat uploads are automatically approved at completion. The reservation
        // can be much older, and background processing can touch updated_at later.
        $eligible = Media::query()->where('purpose', MediaPurpose::Chat->value)
            ->whereNotNull('user_id')->where('upload_status', 'ready')
            ->where('moderation_status', ModerationStatus::Approved->value)
            ->where('moderated_at', '<=', now()->subHours(24));

        $candidates = (clone $eligible)->select(['id', 'user_id'])
            ->whereNotIn('id', ChatMessage::whereNotNull('media_id')->select('media_id'))
            ->doesntHave('libraryItems');

        foreach ($candidates->lazyById(100) as $candidate) {
            $count += DB::transaction(function () use ($candidate, $eligible, $apply, $mediaService): int {
                // ChatPhotos::attach locks this row through message creation.
                // Recheck every reference with current reads after acquiring it.
                $media = (clone $eligible)->whereKey($candidate->id)->where('user_id', $candidate->user_id)
                    ->lockForUpdate()->first();
                if (! $media || ChatMessage::where('media_id', $media->id)->lockForUpdate()->first(['id'])
                    || $media->libraryItems()->lockForUpdate()->first(['id'])) {
                    return 0;
                }
                $owner = User::withTrashed()->whereKey($media->user_id)->lockForUpdate()->first();
                if (! $owner || $owner->isOnLegalHold()) {
                    return 0;
                }

                if ($apply) {
                    $mediaService->delete($media);
                }

                return 1;
            }, 3);
        }
        $this->info($apply ? "Purged $count unattached chat uploads." : "$count unattached chat uploads eligible. Use --apply to purge.");

        return self::SUCCESS;
    }
}
