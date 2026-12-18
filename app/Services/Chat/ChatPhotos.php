<?php

namespace App\Services\Chat;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\RestrictionCapability;
use App\Models\ChatMessage;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaService;
use App\Services\Moderation\RestrictionGate;
use Illuminate\Database\Eloquent\Builder;

final class ChatPhotos
{
    /** @return Builder<Media> */
    public function owned(User $sender): Builder
    {
        abort_if(app(RestrictionGate::class)->denies($sender, RestrictionCapability::MediaUpload), 403);

        return Media::query()->where('user_id', $sender->id)->whereIn('type', [MediaType::Photo->value, MediaType::Video->value])
            ->whereNull('character_id')->where('upload_status', 'ready')->whereNotNull('reviewed_object_id')
            ->where(fn (Builder $eligible) => $eligible
                ->where(fn (Builder $approved) => $approved->where('moderation_status', 'approved')->whereNotNull('submitted_at'))
                ->orWhereIn('moderation_status', ['hidden', 'requested']))
            ->whereIn('purpose', ['gallery', 'library', 'event', 'chat']);
    }

    public function attach(User $sender, string $ulid): Media
    {
        $media = $this->owned($sender)->where('ulid', $ulid)->lockForUpdate()->firstOrFail();
        if ($media->purpose === MediaPurpose::Chat) {
            abort_if(ChatMessage::where('media_id', $media->id)->lockForUpdate()->exists(), 409);
        }

        return $media;
    }

    public function purge(ChatMessage $message): void
    {
        if ($message->media_id === null) {
            return;
        }
        $media = Media::withTrashed()->whereKey($message->media_id)->where('purpose', MediaPurpose::Chat->value)->lockForUpdate()->first();
        if ($media && ! ChatMessage::where('media_id', $media->id)->whereKeyNot($message->id)->exists()) {
            app(MediaService::class)->delete($media);
        }
    }
}
