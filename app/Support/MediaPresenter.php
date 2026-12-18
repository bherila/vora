<?php

namespace App\Support;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Character;
use App\Models\Interest;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\PdqImageService;

/**
 * Serializes Media for API responses. Owner and visitor shapes are deliberately
 * separate: original filenames and review state are useful to the uploader but
 * are identifying metadata that must never reach cross-user surfaces. Admin
 * review stays silent outside adminView().
 *
 * Pure: signed URLs and HLS status are computed by the caller and passed in via
 * $extras (keys: "url" for a signed view URL, "download_url" for an admin-only
 * source download URL, "video" for HLS status), so this class performs no I/O
 * and is trivial to test.
 *
 * @phpstan-type Extras array{url?: ?string, download_url?: ?string, thumbnail_url?: ?string, display_url?: ?string, url_fallback?: ?string, thumbnail_url_fallback?: ?string, live?: ?array<string, mixed>, video?: ?array<string, mixed>}
 */
class MediaPresenter
{
    /**
     * Owner/public representation — no moderation fields.
     *
     * @param  Extras  $extras
     * @return array<string, mixed>
     */
    public static function ownerView(Media $media, array $extras = []): array
    {
        $payload = self::base($media, $extras) + [
            'original_filename' => $media->original_filename,
            // Derived "not yet visible to others" flag (no decision/notes leaked).
            'under_review' => ! $media->isGalleryHidden() && $media->moderation_status !== ModerationStatus::Approved,
            ...($media->isGalleryHidden() ? ['gallery_hidden' => true, 'review_requested' => $media->moderation_status === ModerationStatus::Requested] : []),
            // An upload reserved in private mode and not submitted yet reads
            // "Not submitted". Owner-only and informational: never a gate.
            'submitted' => $media->isSubmitted(),
            'submitted_at' => $media->submitted_at?->toIso8601String(),
        ];
        // Owner listings count the allowlist so an empty one can read "Only me".
        $memberCount = $media->getAttribute('audience_members_count');
        if ($memberCount !== null) {
            $payload['audience_member_count'] = (int) $memberCount;
        }
        // ...and its active public links, for the Privacy check.
        $linkCount = $media->getAttribute('active_share_links_count');
        if ($linkCount !== null) {
            $payload['active_share_link_count'] = (int) $linkCount;
        }
        $editable = self::editable($media);

        return $editable === null ? $payload : $payload + ['editable' => $editable];
    }

    /**
     * What only the uploader sees: where the file sat in the folder they chose
     * and, outside Events, the capture time the browser read from it, kept as
     * sent (often without an offset). Event media shows its interpreted time
     * as `taken_at` instead. Deliberately not part of ownerView(), which
     * adminView() inherits: callers add it only when the viewer is the
     * uploader (MediaResponseService::forUploader()).
     *
     * @return array{source_path: ?string, captured_at: ?string}
     */
    public static function uploaderOnly(Media $media): array
    {
        return [
            'source_path' => $media->source_path,
            'captured_at' => $media->purpose === MediaPurpose::Event ? null : $media->reported_captured_at,
        ];
    }

    /**
     * Cross-user representation. Identifying upload metadata and owner-only
     * review state are intentionally absent.
     *
     * @param  Extras  $extras
     * @return array<string, mixed>
     */
    public static function visitorView(Media $media, array $extras = []): array
    {
        return self::base($media, $extras) + [
            'url_fallback' => $extras['url_fallback'] ?? null,
            'thumbnail_url_fallback' => $extras['thumbnail_url_fallback'] ?? null,
        ];
    }

    /**
     * Admin representation — includes the internal review state and uploader.
     *
     * @param  Extras  $extras
     * @return array<string, mixed>
     */
    public static function adminView(Media $media, array $extras = []): array
    {
        // Review judges the whole image: no display crop here; border_crop
        // previews it instead.
        return ['display_crop' => null] + self::ownerView($media, $extras) + [
            'moderation_status' => $media->moderation_status->value,
            'moderation_notes' => $media->moderation_notes,
            'moderated_at' => $media->moderated_at?->toIso8601String(),
            'moderated_by_user_id' => $media->moderated_by_user_id,
            'download_url' => $extras['download_url'] ?? null,
            // The display copy viewers see instead of the original; reviewed
            // alongside it. Null when the photo has none.
            'display_url' => $extras['display_url'] ?? null,
            'review_version' => $media->reviewVersion(),
            // Dedup signals are admin-only: the exact-bytes hash and a pointer to
            // an earlier item this one was flagged as a likely duplicate of.
            'file_hash' => $media->file_hash,
            'duplicate_of_media_id' => $media->duplicate_of_media_id,
            // The picture inside a photo's solid border, as fractions of the
            // image (MEDIA_PHOTO_BORDERS detect or on), so review can show
            // what would be cropped.
            'border_crop' => PdqImageService::borderCrop($media),
            // An admin chose to show this photo whole despite its border.
            'border_ignored' => $media->photo_border_ignored_at !== null,
            'user' => [
                'id' => $media->user_id,
                'name' => $media->user?->name,
                'email' => $media->user?->email,
            ],
        ];
    }

    /**
     * @param  Extras  $extras
     * @return array<string, mixed>
     */
    private static function base(Media $media, array $extras): array
    {
        return [
            'id' => $media->id,
            'ulid' => $media->ulid,
            'character_id' => $media->character_id,
            'type' => $media->type->value,
            'purpose' => $media->purpose->value,
            'title' => $media->title,
            'mime_type' => $media->mime_type,
            'size_bytes' => $media->size_bytes,
            'audience' => $media->audience->value,
            'discoverable' => $media->discoverable,
            'upload_status' => $media->upload_status,
            'url' => $extras['url'] ?? null,
            'thumbnail_url' => $extras['thumbnail_url'] ?? null,
            'video' => $extras['video'] ?? null,
            // A Live Photo's clip; null for every other item.
            'live' => $extras['live'] ?? null,
            // The original's 4K / high-frame-rate badges; null until read.
            'video_quality' => VideoQuality::payload($media),
            // A video's length for its grid tile; null for photos and until
            // the transcoder's metadata has been read.
            'video_duration_ms' => $media->type->isVideo() ? $media->video_duration_ms : null,
            // The picture inside a solid border, shown instead of the whole
            // image when MEDIA_PHOTO_BORDERS is "on"; null otherwise.
            'display_crop' => PdqImageService::displayCrop($media),
            'interests' => $media->relationLoaded('interests')
                ? $media->interests->map(fn (Interest $i): array => ['id' => $i->id, 'name' => $i->name])->all()
                : [],
            'character' => $media->relationLoaded('character') && $media->character instanceof Character
                ? ['id' => $media->character->id, 'display_name' => $media->character->display_name]
                : null,
            'created_at' => $media->created_at?->toIso8601String(),
        ];
    }

    /**
     * The detail-page editor is capability-by-shape: it exists only when the
     * caller deliberately loaded the owner-management relations before using
     * ownerView(). visitorView() has no path to this data.
     *
     * @return array<string, mixed>|null
     */
    private static function editable(Media $media): ?array
    {
        if (! $media->relationLoaded('audienceMembers') || ! $media->relationLoaded('user')) {
            return null;
        }

        $owner = $media->user;
        if (! $owner instanceof User
            || ! $owner->relationLoaded('characters')) {
            return null;
        }

        return [
            'title' => $media->title,
            'character_id' => $media->character_id,
            'audience' => $media->audience->value,
            'audience_user_ids' => $media->audience === Audience::SpecificPeople
                ? $media->audienceMembers->pluck('user_id')->map('intval')->sort()->values()->all()
                : [],
            'discoverable' => $media->discoverable,
            'characters' => $owner->characters
                ->sortBy('id')
                ->map(fn (Character $character): array => [
                    'id' => $character->id,
                    'display_name' => $character->display_name,
                ])
                ->values()
                ->all(),
        ];
    }
}
