<?php

namespace App\Support;

use App\Models\Media;
use App\Models\Post;
use App\Models\PostAttachment;
use App\Services\Events\EventPhotoVersions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What a viewer hid from their own view with Hide (docs/media/hidden-items.md).
 *
 * This is a preference, never an access rule: a hidden item still opens from
 * its link, behind a cover. It has nothing to do with an admin hiding an
 * upload (moderation status), and review queues ignore it. Like
 * {@see MuteGraph}, the filter belongs in the listing query: before versions
 * are ranked, so the next version takes the card, and before pagination.
 *
 * A viewer's own uploads are never hidden from them.
 */
class HideGraph
{
    /**
     * @param  Builder<Media>  $query
     * @param  string|null  $exceptSet  A hide to leave out, while its item is shown once
     * @return Builder<Media>
     */
    public static function excludeHidden(Builder $query, int $viewerId, ?string $exceptSet = null): Builder
    {
        return $query->whereNot(function (Builder $hidden) use ($viewerId, $exceptSet): void {
            self::onlyHidden($hidden, $viewerId, $exceptSet);
        });
    }

    /**
     * Hidden by its own row, or a version of a photo hidden as a whole, also
     * one that joined the photo afterwards. Every condition is true or false,
     * never NULL, so the negation above keeps every other row.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function onlyHidden(Builder $query, int $viewerId, ?string $exceptSet = null): Builder
    {
        return $query
            ->where(fn (Builder $others) => $others->whereNull('media.user_id')->orWhere('media.user_id', '!=', $viewerId))
            ->where(function (Builder $match) use ($viewerId, $exceptSet): void {
                $match->whereExists(fn (QueryBuilder $own) => $own->selectRaw('1')->from('media_hides')
                    ->whereColumn('media_hides.media_id', 'media.id')->where('media_hides.user_id', $viewerId)
                    ->when($exceptSet !== null, fn (QueryBuilder $q) => $q->where('media_hides.set_ulid', '!=', $exceptSet)));

                // The same three keys a photo's card is grouped by, in the
                // same order (EventPhotoVersions::groupKey()).
                $match->orWhere(fn (Builder $curated) => $curated->whereNotNull('media.curated_group_ulid')
                    ->whereIn('media.curated_group_ulid', self::wholePhotos($viewerId, $exceptSet)
                        ->whereNotNull('hidden_photo.curated_group_ulid')->select('hidden_photo.curated_group_ulid')));
                $match->orWhere(fn (Builder $versions) => $versions->whereNull('media.curated_group_ulid')->whereNotNull('media.version_group_ulid')
                    ->whereIn('media.version_group_ulid', self::wholePhotos($viewerId, $exceptSet)
                        ->whereNull('hidden_photo.curated_group_ulid')->whereNotNull('hidden_photo.version_group_ulid')->select('hidden_photo.version_group_ulid')));
                $match->orWhere(fn (Builder $uploads) => $uploads->whereNull('media.curated_group_ulid')->whereNull('media.version_group_ulid')
                    ->whereIn(DB::raw('COALESCE(media.photo_group_ulid, media.ulid)'), self::wholePhotos($viewerId, $exceptSet)
                        ->whereNull('hidden_photo.curated_group_ulid')->whereNull('hidden_photo.version_group_ulid')
                        ->selectRaw('COALESCE(hidden_photo.photo_group_ulid, hidden_photo.ulid)')));
            });
    }

    /**
     * The viewer's whole-photo hides that cover this item, newest first.
     *
     * @return QueryBuilder rows of media_hides
     */
    public static function wholePhotosCovering(Media $media, int $viewerId): QueryBuilder
    {
        $query = self::wholePhotos($viewerId, null)->select('media_hides.*')->orderByDesc('media_hides.id');
        if ($media->curated_group_ulid !== null) {
            return $query->where('hidden_photo.curated_group_ulid', $media->curated_group_ulid);
        }
        $query->whereNull('hidden_photo.curated_group_ulid');
        if ($media->version_group_ulid !== null) {
            return $query->where('hidden_photo.version_group_ulid', $media->version_group_ulid);
        }

        return $query->whereNull('hidden_photo.version_group_ulid')
            ->whereRaw('COALESCE(hidden_photo.photo_group_ulid, hidden_photo.ulid) = ?', [EventPhotoVersions::groupKey($media)]);
    }

    /** Uncorrelated on purpose: the viewer's few hidden photos are read once per listing. */
    private static function wholePhotos(int $viewerId, ?string $exceptSet): QueryBuilder
    {
        return DB::table('media_hides')->join('media as hidden_photo', 'hidden_photo.id', '=', 'media_hides.media_id')
            ->where('media_hides.user_id', $viewerId)->where('media_hides.whole_photo', true)
            ->when($exceptSet !== null, fn (QueryBuilder $q) => $q->where('media_hides.set_ulid', '!=', $exceptSet));
    }

    /**
     * Leave hidden media out of a post's attachments, so pages and counts agree.
     *
     * @param  Builder<PostAttachment>  $attachments
     * @return Builder<PostAttachment>
     */
    public static function excludeHiddenAttachments(Builder $attachments, int $viewerId): Builder
    {
        return $attachments->whereNot(function (Builder $attachment) use ($viewerId): void {
            self::onlyHiddenAttachments($attachment, $viewerId);
        });
    }

    /**
     * A feed update that would have nothing left to show is left out. Posts
     * people wrote stay, without the hidden attachment.
     *
     * @param  Builder<Post>  $posts
     * @return Builder<Post>
     */
    public static function excludeHiddenUpdates(Builder $posts, int $viewerId): Builder
    {
        return $posts->whereNot(function (Builder $update) use ($viewerId): void {
            $update->where('posts.is_announcement', true)
                ->whereHas('attachments', fn (Builder $hidden) => self::onlyHiddenAttachments($hidden, $viewerId))
                ->whereDoesntHave('attachments', fn (Builder $shown) => self::excludeHiddenAttachments($shown, $viewerId));
        });
    }

    /**
     * @param  Builder<PostAttachment>  $attachments
     * @return Builder<PostAttachment>
     */
    private static function onlyHiddenAttachments(Builder $attachments, int $viewerId): Builder
    {
        return $attachments->where('post_attachments.attachable_type', (new Media)->getMorphClass())
            ->whereExists(self::onlyHidden(Media::query()->withTrashed()->selectRaw('1')
                ->whereColumn('media.id', 'post_attachments.attachable_id'), $viewerId)->toBase());
    }
}
