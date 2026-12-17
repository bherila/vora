<?php

namespace App\Support;

use App\Enums\Audience;
use App\Enums\StoryStatus;
use App\Models\Character;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostAttachment;
use App\Models\Story;
use App\Models\User;
use App\Services\Media\MediaResponseService;
use App\Services\Media\PdqImageService;
use Illuminate\Database\Eloquent\Model;

/**
 * Serializes a Post for API responses. Pure (no I/O). Never exposes moderation
 * state.
 *
 * Enforces the attachment privacy intersection: a privacy-controlled attachment
 * (Character/Media/Story) is only included when the viewer could view it on its
 * own — so a post can never widen the audience of the thing it attaches.
 */
class PostPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function view(
        Post $post,
        ?User $viewer,
        ?MediaResponseService $mediaResponder = null,
        bool $allowMutations = true,
        bool $canViewNonOwnedMedia = true,
    ): array {
        return [
            'id' => $post->id,
            'ulid' => $post->ulid,
            'body' => $post->body,
            'audience' => $post->audience->value,
            'discoverable' => $post->discoverable,
            // Byline inversion (D10): a post published as a persona is presented
            // by the persona alone — the human author is omitted from the
            // payload entirely, not merely left unrendered, so a Separate
            // persona's post can never resolve to its owner client-side.
            // Ownership and moderation remain user-level (post.user_id);
            // adminView() restores the author for the review queues.
            'author' => $post->character_id === null
                ? self::author($post->user, $mediaResponder, $viewer)
                : null,
            'as_character' => self::asCharacter($post, $viewer, $mediaResponder, $canViewNonOwnedMedia),
            'attachments' => $attachments = self::attachments($post, $viewer, $canViewNonOwnedMedia, $mediaResponder),
            'attachment_count' => self::attachmentCount($post, count($attachments)),
            'context_interest' => $post->contextInterest === null ? null : [
                'name' => $post->contextInterest->name,
                'slug' => $post->contextInterest->slug,
            ],
            'reaction_count' => self::reactionCount($post),
            'viewer_reacted' => self::viewerReacted($post, $viewer),
            'comment_count' => (int) ($post->comments_count ?? $post->comments()->count()),
            'created_at' => $post->created_at?->toIso8601String(),
            // Anyone signed in who isn't the author can report the post for abuse.
            'can_report' => $allowMutations && $viewer !== null && $post->user_id !== $viewer->id,
        ] + self::ownerPrivacy($post, $viewer);
    }

    /**
     * Who can see the post, for its author only, so their own posts can say so
     * inline. Persona posts included: the author is the only viewer it names,
     * and it tells them nothing they don't know. "Only me" is a Specific-people
     * allowlist that is empty.
     *
     * @return array{owner_privacy?: array{audience: string, discoverable: bool, only_me: bool}}
     */
    private static function ownerPrivacy(Post $post, ?User $viewer): array
    {
        if ($viewer === null || $post->user_id !== $viewer->id) {
            return [];
        }

        $onlyMe = false;
        if ($post->audience === Audience::SpecificPeople) {
            $members = $post->getAttribute('audience_members_count');
            $onlyMe = (int) ($members ?? $post->audienceMembers()->count()) === 0;
        }

        return ['owner_privacy' => [
            'audience' => $post->audience->value,
            'discoverable' => (bool) $post->discoverable,
            'only_me' => $onlyMe,
        ]];
    }

    /**
     * Admin review payload — includes the internal moderation fields.
     *
     * @return array<string, mixed>
     */
    public static function adminView(Post $post, User $viewer, ?MediaResponseService $mediaResponder = null): array
    {
        return [
            // Moderation must resolve to a human, so the review payload always
            // carries the account author — including for persona posts, where
            // the public view() deliberately omits it.
            'author' => self::author($post->user, $mediaResponder, $viewer),
        ] + self::view($post, $viewer, $mediaResponder) + [
            'moderation_status' => $post->moderation_status->value,
            'moderation_notes' => $post->moderation_notes,
            'moderated_at' => $post->moderated_at?->toIso8601String(),
            'moderated_by_user_id' => $post->moderated_by_user_id,
        ];
    }

    /**
     * Prefer the counts loaded by {@see Post::scopeWithReactionState()} (set on
     * listings to avoid an N+1); fall back to a query for single-item contexts.
     */
    private static function reactionCount(Post $post): int
    {
        return (int) ($post->reactions_count ?? $post->reactions()->count());
    }

    private static function viewerReacted(Post $post, ?User $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }

        if ($post->viewer_reaction_count !== null) {
            return (int) $post->viewer_reaction_count > 0;
        }

        return $post->reactions()->where('user_id', $viewer->id)->exists();
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function author(?User $user, ?MediaResponseService $mediaResponder, ?User $viewer = null): ?array
    {
        return UserPresenter::identity($user, $mediaResponder, $viewer);
    }

    /**
     * The persona a post is published as — the post's sole byline identity
     * (the human author is omitted from view() for persona posts).
     * Ownership and moderation remain user-level.
     *
     * The avatar is serialized via {@see MediaResponseService} (a signed,
     * loadable URL — the same shape CharacterController returns), because a
     * profile-picture media's ULID is not resolvable through the gallery-only
     * /api/media/by-ulid endpoint. When no responder is supplied the avatar is
     * simply omitted.
     *
     * @return array<string, mixed>|null
     */
    private static function asCharacter(
        Post $post,
        ?User $viewer,
        ?MediaResponseService $mediaResponder,
        bool $canViewNonOwnedMedia,
    ): ?array {
        $character = $post->character;
        if ($character === null) {
            return null;
        }

        // Audience-fail fallback: a viewer the character's own audience does
        // not admit still gets the persona *name*, but nothing else — no
        // avatar and no ulid, so the byline renders the name unlinked. Falling
        // back to the human author here would leak exactly what the byline
        // inversion hides (and what the viewer was just denied).
        if (! self::canSee($character, $viewer)) {
            return [
                'id' => $character->id,
                'display_name' => $character->display_name,
                'ulid' => null,
                'avatar' => null,
            ];
        }

        $avatar = $character->profilePicture;
        // An unreviewed persona avatar is shown only to its owner, matching the
        // user-avatar moderation gate in UserPresenter::pictureUrl.
        $showAvatar = $avatar instanceof Media && $mediaResponder !== null
            && ($avatar->isApprovedContent() || $avatar->user_id === $viewer?->id)
            && ($canViewNonOwnedMedia || $avatar->user_id === $viewer?->id);

        return [
            'id' => $character->id,
            'display_name' => $character->display_name,
            'ulid' => $character->ulid,
            'avatar' => $showAvatar ? $mediaResponder->visitorItem($avatar, resolveHls: false) : null,
        ];
    }

    /**
     * How many attachments the post has for this viewer: those presented on
     * the loaded first page, plus every attachment past that page. Listings
     * load one page (Post::listingRelations()) and attachments_count, so a
     * feed update for a large upload batch says how many items it holds while
     * the rest are read from GET /api/posts/by-ulid/{ulid}/attachments.
     * Only announcement updates outgrow a page, and every item they show
     * carries the update's own privacy, so the remainder hides nothing.
     */
    private static function attachmentCount(Post $post, int $presented): int
    {
        if (! $post->relationLoaded('attachments')) {
            return $presented;
        }

        $total = $post->getAttribute('attachments_count');
        $remaining = $total === null ? 0 : max(0, (int) $total - $post->attachments->count());

        return $presented + $remaining;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function attachments(
        Post $post,
        ?User $viewer,
        bool $canViewNonOwnedMedia,
        ?MediaResponseService $mediaResponder,
    ): array {
        if (! $post->relationLoaded('attachments')) {
            return [];
        }

        return self::attachmentPage($post, $post->attachments, $viewer, $canViewNonOwnedMedia, $mediaResponder);
    }

    /**
     * Present one page of a post's attachments (with attachable loaded),
     * applying the same intersection rule as view().
     *
     * @param  iterable<int, PostAttachment>  $attachments
     * @return list<array<string, mixed>>
     */
    public static function attachmentPage(
        Post $post,
        iterable $attachments,
        ?User $viewer,
        bool $canViewNonOwnedMedia = true,
        ?MediaResponseService $mediaResponder = null,
    ): array {
        return collect($attachments)
            ->map(fn (PostAttachment $attachment): ?array => self::attachment(
                $post,
                $attachment->attachable,
                $viewer,
                $canViewNonOwnedMedia,
                $mediaResponder,
            ))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function attachment(
        Post $post,
        ?Model $attachable,
        ?User $viewer,
        bool $canViewNonOwnedMedia,
        ?MediaResponseService $mediaResponder,
    ): ?array {
        // Null when the target was deleted out from under the attachment, or when
        // the intersection rule hides a privacy-controlled item from this viewer.
        if ($attachable === null || ! self::canSee($attachable, $viewer)) {
            return null;
        }

        if ($attachable instanceof Media
            && ! $canViewNonOwnedMedia
            && $attachable->user_id !== $viewer?->id) {
            return null;
        }

        // A human-authored post naming its author's Separate persona reveals
        // the persona-owner link. The same persona may name itself on its own
        // post; owners and admins retain the full attachment for management.
        if ($attachable instanceof Character
            && ! $attachable->is_linked
            && $attachable->user_id === $post->user_id
            && $post->character_id !== $attachable->id
            && ! self::ownerOrAdmin($post->user_id, $viewer)) {
            return null;
        }

        // Historical rows may predate the write-side identity guard. Scrub them
        // for visitors so a click from a persona-reachable post cannot correlate
        // a Separate persona with its owner or another persona.
        if (! self::ownerOrAdmin($post->user_id, $viewer)
            && ContentIdentity::crossesSeparatePersonaBoundary($post->character, $attachable)) {
            return null;
        }

        return match (true) {
            $attachable instanceof Character => ['type' => 'character', 'id' => $attachable->id, 'label' => $attachable->display_name],
            $attachable instanceof Media => ['type' => 'media', 'id' => $attachable->id, 'ulid' => $attachable->ulid, 'media_type' => $attachable->type->value, 'label' => $attachable->title, 'display_crop' => PdqImageService::displayCrop($attachable)] + self::preview($attachable, $mediaResponder),
            $attachable instanceof Story => ['type' => 'story', 'id' => $attachable->id, 'ulid' => $attachable->ulid, 'label' => $attachable->title],
            default => null,
        };
    }

    /**
     * An image the authorized card can show inline, with its app-route retry.
     * A video without a poster frame has no image at all (its fallback would be
     * the original video file), so it keeps the labelled-chip fallback instead.
     *
     * @return array{thumbnail_url: ?string, thumbnail_url_fallback: ?string}
     */
    private static function preview(Media $media, ?MediaResponseService $mediaResponder): array
    {
        return $mediaResponder !== null ? $mediaResponder->visitorPreview($media) : ['thumbnail_url' => null, 'thumbnail_url_fallback' => null];
    }

    /**
     * The intersection gate for privacy-controlled attachments
     * (Character/Media/Story):
     * the viewer must own it / be an admin, or it must be approved, viewable to
     * them by its own audience, and (for stories) published — i.e. the same
     * rule as opening it directly.
     *
     * The owner-active check the policies also apply is intentionally omitted: an
     * attachment is always the post author's own content, and the post is only
     * ever presented when that author is active (the feed filters inactive
     * owners; the single-post policy requires an active owner). Checking it here
     * via Gate would re-fetch every attachment's owner — an N+1 across a feed
     * page — for a condition already guaranteed by the surrounding post.
     */
    private static function canSee(Model $attachable, ?User $viewer): bool
    {
        if (method_exists($attachable, 'trashed') && $attachable->trashed()) {
            return $viewer !== null && $viewer->isAdmin();
        }

        if ($attachable instanceof Character) {
            return $attachable->isViewableBy($viewer);
        }

        if ($attachable instanceof Media) {
            return self::ownerOrAdmin($attachable->user_id, $viewer)
                || ($attachable->isApprovedContent() && $attachable->isViewableBy($viewer));
        }

        if ($attachable instanceof Story) {
            return self::ownerOrAdmin($attachable->user_id, $viewer)
                || ($attachable->status === StoryStatus::Published
                    && $attachable->isApprovedContent()
                    && $attachable->isViewableBy($viewer));
        }

        return true;
    }

    private static function ownerOrAdmin(int $ownerId, ?User $viewer): bool
    {
        return $viewer !== null && ($viewer->isAdmin() || $viewer->id === $ownerId);
    }
}
