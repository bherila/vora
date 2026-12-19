<?php

namespace App\Services\Media;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Models\Character;
use App\Models\Media;
use App\Models\MediaShareLink;
use App\Models\PrivacyAuditLog;
use App\Models\User;
use App\Services\Moderation\RestrictionGate;
use App\Services\Privacy\PrivacyAuditor;
use App\Support\InstanceFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Public, read-only links to one gallery item.
 *
 * An administrator allows an account to create them. That account may share
 * anything it uploaded, and someone else's item only while that item is shared
 * with Everyone. Every link expires (1, 7 or 30 days). Each visit re-checks the
 * whole rule set, so a link stops working as soon as the item is rejected,
 * deleted or narrowed, its owner or persona goes away, or the creator loses the
 * permission or access. The creator, the item's owner and administrators can
 * see and revoke a link.
 */
class ShareLinkService
{
    /** Expiry choices, in days. */
    public const EXPIRY_DAYS = [1, 7, 30];

    public const DEFAULT_EXPIRY_DAYS = 7;

    /** Active links one account may hold for one item, and in all. */
    public const MAX_ACTIVE_PER_ITEM = 10;

    public const MAX_ACTIVE_PER_CREATOR = 200;

    public function __construct(private readonly RestrictionGate $restrictions) {}

    /**
     * Whether $user may create a link to $media now.
     */
    public function canCreate(User $user, Media $media): bool
    {
        if (! $user->share_links_enabled || ! $user->isActive() || ! $user->isApproved()) {
            return false;
        }

        return $this->creatorMayShare($user, $media) && $this->publiclyShowable($media);
    }

    public function canIncludePreview(User $creator, Media $media): bool
    {
        // Previews can outlive the link in someone else's messaging app.
        return $media->user_id === $creator->id;
    }

    public function canIncludeLive(User $creator, Media $media): bool
    {
        return $media->user_id === $creator->id && $media->hasLiveClip() && $media->live_reviewed_object_key !== null;
    }

    /**
     * Whether $user sees and may revoke every link to $media (its owner or an
     * administrator). Other creators see and revoke only their own.
     */
    public function canManageAll(User $user, Media $media): bool
    {
        return $user->isAdmin() || ($media->user_id !== null && $media->user_id === $user->id);
    }

    public function canRevoke(User $user, MediaShareLink $link): bool
    {
        if ($link->created_by_user_id === $user->id) {
            return true;
        }

        $media = $link->media;

        return $media instanceof Media && $this->canManageAll($user, $media);
    }

    /**
     * @return array{link: MediaShareLink, token: string}
     */
    public function create(User $creator, Media $media, int $days, bool $includeLive = false, bool $includePreview = false): array
    {
        if (! in_array($days, self::EXPIRY_DAYS, true)) {
            throw new \InvalidArgumentException('Share links last 1, 7 or 30 days.');
        }

        abort_if($includeLive && ! $this->canIncludeLive($creator, $media), 403);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $link = new MediaShareLink;
        DB::transaction(function () use ($link, $creator, $media, $includeLive, $includePreview, $token, $days): void {
            $media = Media::query()->lockForUpdate()->findOrFail($media->id);
            abort_if($media->isGalleryHidden(), 403);
            abort_if($includePreview && ! $this->canIncludePreview($creator, $media), 403);
            if (! $media->isSubmitted()) {
                abort_unless($this->canCreate($creator, $media), 403);
            }
            $link->forceFill([
                'ulid' => (string) Str::ulid(),
                'media_id' => $media->id,
                'created_by_user_id' => $creator->id,
                'include_live' => $includeLive,
                'include_preview' => $includePreview,
                'token_hash' => MediaShareLink::hashToken($token),
                'token' => $token,
                'expires_at' => now()->addDays($days),
            ])->save();
            // A public link shares the item as an edit widening its privacy
            // does: an unsubmitted upload counts as submitted from now on.
            // The policy itself stays unchanged. Record the new grant.
            if ($media->user_id === $creator->id && $media->isGalleryMedia() && ! $media->isSubmitted()) {
                $media->forceFill(['submitted_at' => $media->freshTimestamp()])->save();
                $policy = $media->privacySnapshot();
                app(PrivacyAuditor::class)->record($media, $creator, $policy, $policy, request(), PrivacyAuditLog::ACTION_SHARE_LINK);
            }
        });

        return ['link' => $link, 'token' => $token];
    }

    public function revoke(MediaShareLink $link, User $by): void
    {
        if ($link->revoked_at !== null) {
            return;
        }

        $link->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $by->id])->save();
    }

    public function findByToken(string $token): ?MediaShareLink
    {
        return MediaShareLink::query()
            ->where('token_hash', MediaShareLink::hashToken($token))
            ->with(['media.character', 'media.user', 'creator'])
            ->first();
    }

    /**
     * Whether a visitor without an account may open the link now.
     */
    public function isUsable(MediaShareLink $link): bool
    {
        $media = $link->media;
        $creator = $link->creator;

        return $link->isActive()
            && $media instanceof Media
            && $creator instanceof User
            && ! $creator->trashed()
            && $creator->share_links_enabled
            && $creator->isActive()
            && $creator->isApproved()
            && $this->creatorMayShare($creator, $media)
            && $this->publiclyShowable($media);
    }

    /**
     * Links $user may see for $media, newest first: live links and recent history for its owner
     * or an administrator, otherwise the ones $user created.
     *
     * @return Collection<int, MediaShareLink>
     */
    public function visibleLinks(User $user, Media $media): Collection
    {
        // The per-item cap applies per creator. Owners and admins may have
        // more than one page of active links across all creators.
        $recent = $this->visibleQuery($user, $media)->latest('id')->limit(100)->pluck('id');

        return $this->visibleQuery($user, $media)
            ->where(fn (Builder $query) => $query->active()->orWhereIn('id', $recent))
            ->with('creator')
            ->latest('id')
            ->get();
    }

    /**
     * Whether $user has any link to $media to look at or revoke.
     */
    public function hasVisibleLinks(User $user, Media $media): bool
    {
        return $this->visibleQuery($user, $media)->exists();
    }

    public function activeCount(User $creator, ?Media $media = null): int
    {
        return MediaShareLink::query()
            ->where('created_by_user_id', $creator->id)
            ->when($media instanceof Media, fn ($query) => $query->where('media_id', $media?->id))
            ->active()
            ->count();
    }

    public function recordView(MediaShareLink $link): void
    {
        MediaShareLink::query()->whereKey($link->id)->increment('view_count', 1, [
            // MariaDB 10.6 can give the first required TIMESTAMP an implicit
            // ON UPDATE CURRENT_TIMESTAMP. Keep the stored deadline unchanged
            // when counting a page view, including concurrent requests.
            'expires_at' => DB::raw('expires_at'),
            'last_viewed_at' => now(),
        ]);
    }

    /**
     * The name the public page shows: a persona's own name for persona media,
     * never the account behind it.
     */
    public function byline(Media $media): ?string
    {
        if ($media->character_id !== null) {
            return $media->character instanceof Character ? $media->character->display_name : null;
        }

        $owner = $media->user;

        return $owner instanceof User ? ($owner->display_name ?: null) : null;
    }

    /** @return Builder<MediaShareLink> */
    private function visibleQuery(User $user, Media $media): Builder
    {
        return MediaShareLink::query()
            ->where('media_id', $media->id)
            ->when(! $this->canManageAll($user, $media), fn (Builder $query) => $query->where('created_by_user_id', $user->id));
    }

    /**
     * The owner may share anything of theirs; anyone else only an item shared
     * with Everyone that they can see themselves.
     */
    private function creatorMayShare(User $creator, Media $media): bool
    {
        if ($media->user_id !== null && $media->user_id === $creator->id) {
            return true;
        }

        return $media->audience === Audience::Everyone
            && ! $this->restrictions->denies($creator, RestrictionCapability::MediaView)
            && $creator->can('view', $media);
    }

    /**
     * The item itself may be shown to someone without an account: a ready,
     * approved gallery item whose owner (and persona) are still there.
     */
    private function publiclyShowable(Media $media): bool
    {
        if ($media->trashed()
            || $media->purpose !== MediaPurpose::Gallery
            || ! $media->isReady()
            || ! $media->isApprovedContent()
            || ! InstanceFeatures::enabled('galleries')) {
            return false;
        }

        $owner = $media->user;
        if (! $owner instanceof User || $owner->trashed() || ! $owner->isActive() || ! $owner->isApproved()) {
            return false;
        }

        return $media->character_id === null || $media->character instanceof Character;
    }
}
