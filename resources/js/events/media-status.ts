import { t } from '@/lib/i18n';
import type { MediaItem } from '@/media/types';

export const EVENT_REFRESH_LIMIT = 40;

/** About fifteen minutes maximum, with fewer requests while work continues. */
export function eventRefreshDelay(attempt: number): number {
  return attempt < 6 ? 5_000 : attempt < 16 ? 15_000 : 30_000;
}

export function mediaNeedsRefresh(item: MediaItem): boolean {
  return item.upload_status === 'pending' || item.under_review === true
    || item.upload_status === 'ready' && item.type === 'video' && item.video?.status === 'processing'
    // The still is shared already; refresh until its Live clip can play.
    || item.upload_status === 'ready' && item.live?.status === 'processing';
}

/** Attendees can open it: nothing is left to upload, review or prepare. */
export function isShared(item: MediaItem): boolean {
  return item.upload_status === 'ready' && !item.gallery_hidden && !item.under_review
    && !(item.type === 'video' && item.video?.status === 'processing')
    && !!(item.type === 'photo' ? item.url : item.video?.master_url);
}

export function eventMediaStatus(item: MediaItem): string {
  if (item.upload_status === 'pending') return t('Uploading');
  if (item.upload_status !== 'ready') return t('Unavailable');
  if (item.gallery_hidden) return item.review_requested ? t('Review requested') : t('Hidden by admin');
  if (item.under_review) return t('Awaiting review');
  if (item.type === 'video' && item.video?.status === 'processing') return t('Preparing video');
  return isShared(item) ? t('Shared') : t('Unavailable');
}
