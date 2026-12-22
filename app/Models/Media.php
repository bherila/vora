<?php

namespace App\Models;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\OriginalDownloadOverride;
use App\Services\Events\EventAccess;
use App\Services\Media\MediaObjectService;
use App\Services\Media\PhotoVersionGroups;
use App\Support\HeifPhoto;
use App\Support\InstanceFeatures;
use App\Traits\HasPrivacyPolicy;
use App\Traits\Moderatable;
use App\Traits\SerializesDatesAsLocal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A photo or video uploaded by a user. Stored in R2 via a presigned upload;
 * videos additionally get transcoded to HLS by the external s3-hls service.
 *
 * Privacy (audience) and admin review (moderation) are provided by the shared
 * HasPrivacyPolicy/Moderatable traits. Moderation state is internal and must
 * never be serialized to the owner.
 */
class Media extends Model
{
    use HasFactory;
    use HasPrivacyPolicy {
        scopeViewableBy as private scopeAudienceViewableBy;
        isViewableBy as private isAudienceViewableBy;
        audienceAllows as private genericAudienceAllows;
    }
    use Moderatable;
    use SerializesDatesAsLocal;
    use SoftDeletes {
        forceDelete as private forceDeleteRow;
    }

    public function save(array $options = []): bool
    {
        return app(MediaObjectService::class)->save($this, fn () => parent::save($options));
    }

    public function forceDelete(): ?bool
    {
        return app(MediaObjectService::class)->purge($this, fn () => $this->forceDeleteRow());
    }

    protected $table = 'media';

    /**
     * HLS resolution fields are internal plumbing, not part of API responses.
     *
     * @var list<string>
     */
    protected $hidden = [
        'object_key',
        'upload_request_id', 'upload_request_hash',
        'original_object_id',
        'reviewed_object_id',
        'thumbnail_object_id',
        'reviewed_thumbnail_object_id',
        'display_object_id',
        'reviewed_display_object_id',
        'live_object_id',
        'live_reviewed_object_id',
        'hls_content_id',
        'live_disk',
        'live_object_key',
        'live_reviewed_object_key',
        'live_original_filename',
        'live_expected_size_bytes',
        'live_content_id',
        'live_hls_content_id',
        'live_hls_checked_at',
        'hls_checked_at',
        'hls_similar_content_ids',
        'hls_similarity_checked_at',
        'processing_excluded_at',
        'processing_exclusion_attempted_at',
        'derived_lookup_attempted_at',
        'derived_lookup_attempts',
        'derived_lookup_alerted_at',
        'processing_exclusion_failures',
        'reviewed_object_key',
        'reviewed_thumbnail_key',
        'thumbnail_key',
        'display_key',
        'reviewed_display_key',
        'display_width',
        'display_height',
        'multipart_upload_id',
        'multipart_part_size_bytes',
        'multipart_expected_size_bytes',
        'multipart_max_part_number',
        'multipart_initiated_at',
        // Dedup plumbing is internal; only the admin presenter exposes it.
        'file_hash',
        'duplicate_of_media_id',
        // Names a row that may belong to another uploader or be hidden now.
        'curated_group_ulid', 'version_cover', 'photo_colour_score',
        'version_group_ulid',
        'version_sha256', 'version_hash', 'version_width', 'version_height', 'version_attempted_at', 'version_inherited',
        'pdq_hash',
        'pdq_checked_at',
        'photo_border',
        'photo_border_checked_at',
        'photo_border_ignored_at',
        'photo_border_ignored_by_user_id',
        'border_pdq_hash',
        'border_pdq_pending',
        'photo_border_kept',
        'video_metadata_checked_at',
        'video_has_trickplay',
        // The browser's raw capture time for a private upload; owner-only.
        'reported_captured_at',
        // Where the file sat in the folder its owner chose; uploader-only
        // (MediaPresenter::uploaderOnly()).
        'source_path',
    ];

    /**
     * Owner-settable attributes only. Moderation columns are intentionally
     * excluded — they are written solely through the Moderatable trait.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'character_id',
        'event_id',
        'ulid',
        'type',
        'purpose',
        'disk',
        'object_key',
        'reviewed_object_key',
        'thumbnail_key',
        'display_key',
        'live_disk',
        'live_object_key',
        'live_original_filename',
        'live_mime_type',
        'live_expected_size_bytes',
        'live_content_id',
        'reviewed_thumbnail_key',
        'reviewed_display_key',
        'original_filename',
        'mime_type',
        'perceptual_hash',
        'file_hash',
        'duplicate_of_media_id',
        'size_bytes',
        'title',
        'upload_status',
        'multipart_upload_id',
        'multipart_part_size_bytes',
        'multipart_expected_size_bytes',
        'multipart_max_part_number',
        'multipart_initiated_at',
        'audience',
        'discoverable',
        'announce_on_approval',
        'canonical_post_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MediaType::class,
            'purpose' => MediaPurpose::class,
            'audience' => Audience::class,
            'discoverable' => 'boolean',
            'announce_on_approval' => 'boolean',
            'moderation_status' => ModerationStatus::class,
            'original_download' => OriginalDownloadOverride::class,
            'moderated_at' => 'datetime',
            'hls_checked_at' => 'datetime',
            'live_hls_checked_at' => 'datetime',
            'live_size_bytes' => 'integer',
            'live_expected_size_bytes' => 'integer',
            'live_duration_ms' => 'integer',
            'hls_similar_content_ids' => 'array',
            'hls_similarity_checked_at' => 'datetime',
            'processing_excluded_at' => 'datetime',
            'processing_exclusion_attempted_at' => 'datetime',
            'derived_lookup_attempted_at' => 'datetime',
            'derived_lookup_attempts' => 'integer',
            'derived_lookup_alerted_at' => 'datetime',
            'processing_exclusion_failures' => 'integer',
            'pdq_checked_at' => 'datetime',
            'photo_border' => 'array',
            'photo_border_checked_at' => 'datetime',
            'photo_border_ignored_at' => 'datetime',
            'border_pdq_pending' => 'boolean',
            'photo_border_kept' => 'float',
            'size_bytes' => 'integer',
            'multipart_part_size_bytes' => 'integer',
            'multipart_expected_size_bytes' => 'integer',
            'multipart_max_part_number' => 'integer',
            'multipart_initiated_at' => 'datetime',
            'character_id' => 'integer',
            'event_id' => 'integer',
            'display_width' => 'integer',
            'display_height' => 'integer',
            'photo_width' => 'integer',
            'photo_height' => 'integer',
            'photo_pixel_area' => 'integer',
            'photo_metadata_score' => 'integer',
            'photo_metadata' => 'array',
            'captured_at' => 'datetime',
            'gallery_sort_at' => 'datetime',
            'video_duration_ms' => 'integer',
            'video_width' => 'integer',
            'video_height' => 'integer',
            'video_fps' => 'float',
            'video_metadata_checked_at' => 'datetime',
            'video_has_trickplay' => 'boolean',
            'submitted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Every row gets a gallery position: its capture time when known,
        // otherwise when the upload began.
        static::creating(function (Media $media): void {
            $media->gallery_sort_at ??= $media->captured_at ?? $media->created_at ?? $media->freshTimestamp();
            // Every upload goes straight to its destination, except one
            // reserved in private mode, which sets submitted_at to null itself
            // and is submitted later (UploadSubmitService).
            if (! array_key_exists('submitted_at', $media->getAttributes())) {
                $media->submitted_at = $media->freshTimestamp();
            }
        });
        // A version group belongs to one place: a photo moved into an Event
        // compares again with that Event's photos, never with its old group.
        static::updating(function (Media $media): void {
            if ($media->isDirty(['thumbnail_key', 'disk', 'reviewed_object_key'])) {
                $media->photo_colour_score = null;
            }
            if ($media->isDirty(['disk', 'reviewed_object_key'])) {
                $media->forceFill(['version_sha256' => null, 'version_hash' => null, 'version_width' => null, 'version_height' => null, 'version_attempted_at' => null]);
            }
            if ($media->isDirty(['purpose', 'event_id', 'disk', 'reviewed_object_key'])) {
                $media->version_inherited = false;
                $media->version_group_ulid = null;
            }
        });
        static::saved(fn (Media $media) => app(PhotoVersionGroups::class)->assign($media));
        // A soft delete ends an Event pin too: restoring the upload publishes
        // it again, but does not put it back above the gallery.
        static::deleted(fn (Media $media) => EventMediaPin::query()->where('media_id', $media->id)->delete());
    }

    /**
     * Whether the transcoder has produced HLS output for this video (its
     * content id has been resolved and cached).
     */
    public function isHlsReady(): bool
    {
        return $this->type === MediaType::Video && $this->hls_content_id !== null;
    }

    /** A Live Photo: a still whose motion clip landed with it. */
    public function hasLiveClip(): bool
    {
        return $this->type === MediaType::Photo && $this->live_object_key !== null && $this->live_disk !== null;
    }

    /** The clip's bytes to play and download: its reviewed copy, as for the still. */
    public function livePlaybackObjectKey(): ?string
    {
        if (! $this->hasLiveClip()) {
            return null;
        }

        return ! $this->isRejected() && $this->live_reviewed_object_key !== null
            ? $this->live_reviewed_object_key
            : $this->live_object_key;
    }

    public function isLiveHlsReady(): bool
    {
        return $this->hasLiveClip() && $this->live_hls_content_id !== null;
    }

    /** Total stored bytes of the item: the still plus its Live clip. */
    public function storedBytes(): ?int
    {
        return $this->size_bytes === null ? null : $this->size_bytes + (int) $this->live_size_bytes;
    }

    /**
     * Saved frames, in playback order.
     *
     * @return HasMany<VideoMoment, $this>
     */
    public function moments(): HasMany
    {
        return $this->hasMany(VideoMoment::class)->orderBy('time_ms');
    }

    /**
     * Chapters in playback order.
     *
     * @return HasMany<VideoChapter, $this>
     */
    public function chapters(): HasMany
    {
        return $this->hasMany(VideoChapter::class)->orderBy('start_ms');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Post, $this> */
    public function canonicalPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'canonical_post_id');
    }

    /**
     * The feed update announcing this item, possibly with others from the
     * same upload batch. Not the item's own discussion: see canonicalPost().
     *
     * @return BelongsTo<Post, $this>
     */
    public function announcementPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'announcement_post_id');
    }

    /**
     * The earlier item this one was flagged as a likely duplicate of, if any.
     *
     * @return BelongsTo<Media, $this>
     */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'duplicate_of_media_id');
    }

    /**
     * Optional character this media is associated with. When present, the media
     * inherits the character's audience and allowlist.
     *
     * @return BelongsTo<Character, $this>
     */
    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /** @return BelongsToMany<MediaTag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(MediaTag::class, 'media_tag_assignments')->orderBy('name');
    }

    /**
     * @return BelongsToMany<Interest, $this>
     */
    public function interests(): BelongsToMany
    {
        return $this->belongsToMany(Interest::class, 'media_interests')->withTimestamps();
    }

    /**
     * Public share links to this item, revoked and expired ones included.
     *
     * @return HasMany<MediaShareLink, $this>
     */
    public function shareLinks(): HasMany
    {
        return $this->hasMany(MediaShareLink::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** Event publication access is independent of the generic media audience. */
    public function audienceAllows(User $viewer): bool
    {
        if ($this->hiddenByInstanceFrom($viewer)) {
            return false;
        }

        if ($this->purpose === MediaPurpose::Event && $viewer->id !== $this->user_id
            && ! app(EventAccess::class)->canView($viewer, $this->event)) {
            return false;
        }

        return $this->genericAudienceAllows($viewer);
    }

    public function isViewableBy(?User $viewer): bool
    {
        // Private grants are checked by the conversation and Library services.
        if ($this->purpose === MediaPurpose::Chat
            || ($this->isGalleryHidden() && $viewer?->id !== $this->user_id && ! $viewer?->isAdmin())
            || $this->hiddenByInstanceFrom($viewer)) {
            return false;
        }

        if ($this->purpose === MediaPurpose::Event && $viewer !== null && ! $viewer->isAdmin()
            && ($viewer->trashed() || ! $viewer->isActive() || ! $viewer->isApproved())) {
            return false;
        }

        return $this->isAudienceViewableBy($viewer);
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function scopeViewableBy(Builder $query, ?User $viewer): Builder
    {
        $query->where('media.purpose', '!=', MediaPurpose::Chat->value);
        $this->scopeAudienceViewableBy($query, $viewer);
        if ($viewer?->isAdmin()) {
            return $query;
        }

        $query->where(function (Builder $visible) use ($viewer): void {
            $visible->whereNotIn('media.moderation_status', [ModerationStatus::Hidden->value, ModerationStatus::Requested->value]);
            if ($viewer instanceof User) {
                $visible->orWhere('media.user_id', $viewer->id);
            }
        });

        if (! InstanceFeatures::enabled('galleries')) {
            // Without profiles nobody else sees gallery media, but its owner
            // still sees their own uploads ("Your media").
            $query->where(function (Builder $gallery) use ($viewer): void {
                $gallery->where('media.purpose', '!=', MediaPurpose::Gallery->value);
                if ($viewer instanceof User) {
                    $gallery->orWhere('media.user_id', $viewer->id);
                }
            });
        }

        return $query->where(function (Builder $visible) use ($viewer): void {
            $visible->where('media.purpose', '!=', MediaPurpose::Event->value);
            if (! $viewer instanceof User || $viewer->trashed() || ! $viewer->isActive() || ! $viewer->isApproved()) {
                return;
            }
            $visible->orWhere(function (Builder $eventMedia) use ($viewer): void {
                $eventMedia->where('media.purpose', MediaPurpose::Event->value)->where(function (Builder $access) use ($viewer): void {
                    $access->where('media.user_id', $viewer->id)->orWhere(function (Builder $publication) use ($viewer): void {
                        $publication->where('upload_status', 'ready')->where('moderation_status', 'approved')
                            ->whereHas('user', fn (Builder $owner) => $owner->active()->whereNotNull('approved_at'))
                            ->whereHas('event', fn (Builder $events) => app(EventAccess::class)->visibleTo($events, $viewer));
                    });
                });
            });
        });
    }

    public function isGalleryHidden(): bool
    {
        return in_array($this->moderation_status, [ModerationStatus::Hidden, ModerationStatus::Requested], true);
    }

    public function hideFromGalleries(User $admin, ?string $notes): void
    {
        $this->setModeration(ModerationStatus::Hidden, $admin, $notes);
        $this->shareLinks()->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by_user_id' => $admin->id]);
    }

    public function isGalleryMedia(): bool
    {
        return $this->purpose === MediaPurpose::Gallery;
    }

    /**
     * Gallery media belongs to profiles: an instance without them (an
     * event-only instance) shows it to nobody but its owner and admins. The
     * owner can always see, filter and delete their own uploads.
     */
    public function hiddenByInstanceFrom(?User $viewer): bool
    {
        return $this->isGalleryMedia() && ! InstanceFeatures::enabled('galleries')
            && ! ($viewer instanceof User && ($viewer->isAdmin() || $viewer->id === $this->user_id));
    }

    /**
     * Whether the owner has submitted this upload. Never a visibility gate
     * (privacy is the audience); it drives the "Not submitted" badge, a
     * filter and counts, and keeps an upload waiting for Submit out of the
     * feed. A row loaded without the column counts as submitted, as every
     * row did before private uploads.
     */
    public function isSubmitted(): bool
    {
        return ! array_key_exists('submitted_at', $this->getAttributes()) || $this->submitted_at !== null;
    }

    /** Item eligibility only. The caller must authorize the administrator separately. */
    public function isPendingEventUpload(): bool
    {
        return $this->purpose === MediaPurpose::Event && $this->isReady() && $this->isSubmitted()
            && $this->isPendingReview() && ! $this->trashed();
    }

    public function canBatchApproveEventPhoto(): bool
    {
        return $this->isPendingEventUpload() && $this->type === MediaType::Photo
            && ! $this->requiresPhotoPreview() && ! $this->hasLiveClip();
    }

    /**
     * The owner's uploads reserved in private mode and not submitted yet.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function scopeNotSubmitted(Builder $query): Builder
    {
        return $query->whereNull('media.submitted_at');
    }

    public function supportsMultipartUpload(): bool
    {
        return in_array($this->purpose, [MediaPurpose::Gallery, MediaPurpose::Library, MediaPurpose::Event, MediaPurpose::Chat], true);
    }

    /** @return HasMany<LibraryItem, $this> */
    public function libraryItems(): HasMany
    {
        return $this->hasMany(LibraryItem::class);
    }

    public function isProfilePicture(): bool
    {
        return $this->purpose === MediaPurpose::ProfilePicture;
    }

    public function isReady(): bool
    {
        return $this->upload_status === 'ready';
    }

    public function requiresPhotoPreview(): bool
    {
        return $this->type === MediaType::Photo && HeifPhoto::isMimeType($this->mime_type);
    }

    /** Privacy-safe download names are independent of the uploader's filename. */
    public function downloadExtension(): string
    {
        return match (strtolower($this->mime_type)) {
            'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif',
            'image/heic' => 'heic', 'image/heif' => 'heif',
            'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-matroska' => 'mkv',
            default => 'jpg',
        };
    }

    /**
     * The PDQ hashes that identify this photo: its own and, when it has a
     * solid border, that of the picture inside it. Duplicate checks compare
     * every pair, so the same picture with and without its border matches.
     *
     * @return list<string>
     */
    public function pdqHashes(): array
    {
        return array_values(array_filter([$this->pdq_hash, $this->border_pdq_hash], is_string(...)));
    }

    /**
     * A reviewed copy is an immutable snapshot: approved media plays from it, and
     * a pending video prepared before review is reviewed from the same bytes it
     * will publish. Rejection and re-upload clear the reviewed keys.
     */
    public function playbackObjectKey(): string
    {
        if (! $this->isRejected() && $this->reviewed_object_key !== null) {
            return $this->reviewed_object_key;
        }

        return $this->object_key;
    }

    /**
     * Identifies the stored bytes an administrator is reviewing. It changes
     * when a reviewed copy is made, so an approval sent from a review page
     * loaded before pre-review preparation cannot publish a copy it never saw.
     */
    public function reviewVersion(): string
    {
        // A Live clip is part of what is approved; other items keep their version.
        $live = $this->livePlaybackObjectKey();

        // So is a display copy; items without one keep their version.
        $display = $this->playbackDisplayKey();

        return substr(hash('sha256', $this->playbackObjectKey().'|'.$this->playbackThumbnailKey()
            .($this->isGalleryHidden() ? '|'.$this->moderation_status->value : '')
            .($live !== null ? '|'.$live : '').($display !== null ? '|display:'.$display : '')), 0, 16);
    }

    public function playbackThumbnailKey(): ?string
    {
        if (! $this->isRejected() && $this->reviewed_thumbnail_key !== null) {
            return $this->reviewed_thumbnail_key;
        }

        return $this->thumbnail_key;
    }

    /**
     * The display copy viewers show instead of the original: a JPEG of at
     * most 2048 pixels on its longest edge (docs/media/storage-and-buckets.md).
     * Approved media serves its immutable reviewed copy, as for thumbnails.
     * Null for videos, small photos the browser left as they were, and
     * uploads whose copy could not be made.
     */
    public function playbackDisplayKey(): ?string
    {
        if ($this->type !== MediaType::Photo) {
            return null;
        }
        if (! $this->isRejected() && $this->reviewed_display_key !== null) {
            return $this->reviewed_display_key;
        }

        return $this->display_key;
    }

    /**
     * Only completed uploads can be moderated. Pending videos and Live
     * Photos enter the queue once their stable review copies exist.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function scopeInReviewQueue(Builder $query): Builder
    {
        return $query->where('purpose', '!=', MediaPurpose::Chat->value)->where('upload_status', 'ready')
            ->where(fn (Builder $rows) => $rows->where('moderation_status', '!=', ModerationStatus::Pending->value)
                ->orWhere(fn (Builder $copied) => $copied
                    ->where(fn (Builder $video) => $video->where('type', '!=', MediaType::Video->value)->orWhereNotNull('reviewed_object_key'))
                    ->where(fn (Builder $clip) => $clip->whereNull('live_object_key')->orWhereNotNull('live_reviewed_object_key'))));
    }

    /**
     * Restrict a listing to a single media type. A null type is a no-op so
     * callers can pass an optional filter straight through.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public function scopeOfType(Builder $query, ?MediaType $type): Builder
    {
        if ($type === null) {
            return $query;
        }

        return $query->where('type', $type->value);
    }

    /**
     * Restrict a listing to rows tagged with at least one of the given interest
     * ids. An empty list is a no-op. Uses whereHas so it composes with the other
     * listing scopes without duplicating rows.
     *
     * @param  Builder<Media>  $query
     * @param  list<int>  $interestIds
     * @return Builder<Media>
     */
    public function scopeWithAnyInterest(Builder $query, array $interestIds): Builder
    {
        if ($interestIds === []) {
            return $query;
        }

        return $query->whereHas('interests', function (Builder $q) use ($interestIds): void {
            $q->whereIn('interests.id', $interestIds);
        });
    }
}
