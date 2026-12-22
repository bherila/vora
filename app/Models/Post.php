<?php

namespace App\Models;

use App\Enums\Audience;
use App\Enums\ModerationStatus;
use App\Support\HideGraph;
use App\Traits\HasPrivacyPolicy;
use App\Traits\Moderatable;
use App\Traits\SerializesDatesAsLocal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A short text post — the building block of the follower feed. Reuses the shared
 * privacy (audience/discoverable) and admin-review plumbing, exactly like Media
 * and Story, plus content attachments and an optional Interest context.
 */
class Post extends Model
{
    use HasFactory;
    use HasPrivacyPolicy;
    use Moderatable;
    use SerializesDatesAsLocal;
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'character_id',
        'ulid',
        'body',
        'audience',
        'discoverable',
        'is_announcement',
        'context_interest_id',
        'is_feed_hidden',
        'comment_revision',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => Audience::class,
            'discoverable' => 'boolean',
            'is_announcement' => 'boolean',
            'is_feed_hidden' => 'boolean',
            'comment_revision' => 'integer',
            'moderation_status' => ModerationStatus::class,
            'moderated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The persona this post is published as, if any. Ownership stays with the
     * user; the character is only the surfaced identity.
     *
     * @return BelongsTo<Character, $this>
     */
    public function character(): BelongsTo
    {
        return $this->belongsTo(Character::class);
    }

    /** @return BelongsTo<Interest, $this> */
    public function contextInterest(): BelongsTo
    {
        return $this->belongsTo(Interest::class, 'context_interest_id');
    }

    protected static function booted(): void
    {
        static::deleting(function (Post $post): void {
            if (! $post->isForceDeleting()) {
                Media::query()->where('canonical_post_id', $post->id)->update(['canonical_post_id' => null]);
                Story::query()->where('canonical_post_id', $post->id)->update(['canonical_post_id' => null]);
            }
        });
    }

    /**
     * @return HasMany<PostAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(PostAttachment::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Attachments listings load and present per post: the first page. A feed
     * update for a large upload batch holds every item of the batch; the
     * rest are read a page at a time (GET /api/posts/{ulid}/attachments).
     */
    public const ATTACHMENT_PAGE_SIZE = 48;

    /**
     * What a post listing or page eager-loads: its author and identity, and
     * the first page of attachments (limited per post) with their total in
     * attachments_count (callers add withCount/loadCount of
     * {@see self::attachmentCount()}). Media the viewer hid from their own
     * view is left out of both.
     *
     * @return array<int|string, mixed>
     */
    public static function listingRelations(?User $viewer): array
    {
        return [
            'user.profilePicture',
            'character.profilePicture',
            'contextInterest',
            'attachments' => function (HasMany $attachments) use ($viewer): void {
                if ($viewer instanceof User) {
                    HideGraph::excludeHiddenAttachments($attachments->getQuery(), $viewer->id);
                }
                $attachments->limit(self::ATTACHMENT_PAGE_SIZE);
            },
            'attachments.attachable',
        ];
    }

    /** @return array<string, \Closure> For withCount()/loadCount(), as listingRelations() lists them. */
    public static function attachmentCount(?User $viewer): array
    {
        return ['attachments' => function (Builder $attachments) use ($viewer): void {
            if ($viewer instanceof User) {
                HideGraph::excludeHiddenAttachments($attachments, $viewer->id);
            }
        }];
    }

    /**
     * @return HasMany<PostReaction, $this>
     */
    public function reactions(): HasMany
    {
        return $this->hasMany(PostReaction::class);
    }

    /**
     * @return HasMany<PostComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(PostComment::class);
    }

    /**
     * Load the engagement summary the presenter needs in one place — reaction
     * count, whether $viewer reacted, and comment count — without an N+1 across a
     * listing.
     *
     * @param  Builder<Post>  $query
     * @return Builder<Post>
     */
    public function scopeWithEngagementCounts(Builder $query, ?User $viewer): Builder
    {
        return $query
            ->withCount('reactions')
            // Count only the comments this viewer may see, so comment_count agrees
            // with the comments listing (including hiding replies orphaned by a
            // moderated-away parent) and never leaks moderation state.
            ->withCount(['comments' => fn (Builder $inner) => $inner->threadVisibleTo($viewer)])
            ->withCount(['reactions as viewer_reaction_count' => function (Builder $inner) use ($viewer): void {
                $inner->where('user_id', $viewer?->id);
            }]);
    }

    /**
     * Admin variant of {@see scopeWithEngagementCounts}: comment_count reflects
     * every comment regardless of moderation state, so the review payload's count
     * matches the comment-moderation listing instead of under-reporting once a
     * comment is rejected. Reaction state is unchanged.
     *
     * @param  Builder<Post>  $query
     * @return Builder<Post>
     */
    public function scopeWithAdminEngagementCounts(Builder $query, ?User $viewer): Builder
    {
        return $query
            ->withCount('reactions')
            ->withCount('comments')
            ->withCount(['reactions as viewer_reaction_count' => function (Builder $inner) use ($viewer): void {
                $inner->where('user_id', $viewer?->id);
            }]);
    }
}
