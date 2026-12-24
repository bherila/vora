import { fetchWrapper } from '@/fetchWrapper';
import { formatLocale, t } from '@/lib/i18n';

export interface NotificationItem {
  id: string;
  type: string | null;
  data: {
    actor_name?: string;
    url?: string;
    type?: string;
    item_type?: string;
    [key: string]: unknown;
  };
  read_at: string | null;
  created_at: string | null;
}

export interface NotificationPage {
  success: boolean;
  data: NotificationItem[];
  meta: { current_page: number; last_page: number; total: number; has_more: boolean; unsubmitted_uploads?: number };
}

export const NOTIFICATIONS_READ = 'vora:notifications-read';
export interface NotificationReadChange { id: string | null; readAt: string }

export async function loadNotifications(page: number): Promise<NotificationPage> {
  const response = await fetchWrapper.get(`/api/notifications?page=${page}`) as NotificationPage;
  if (response?.success !== true || !Array.isArray(response.data) || !response.meta) {
    throw new Error(t('Could not load notifications.'));
  }
  return response;
}

export async function loadNotificationCount(): Promise<number> {
  const response = await fetchWrapper.get('/api/notifications/unread-count') as { success: boolean; data: { count: number } };
  if (response?.success !== true || typeof response.data?.count !== 'number') {
    throw new Error(t('Could not load the unread count.'));
  }
  return response.data.count;
}

export async function markNotificationsRead(id: string | null): Promise<void> {
  const url = id === null ? '/api/notifications/read-all' : `/api/notifications/${encodeURIComponent(id)}/read`;
  const response = await fetchWrapper.post(url, {}) as { success: boolean };
  if (response?.success !== true) throw new Error(t('Could not mark notifications as read.'));
  window.dispatchEvent(new CustomEvent<NotificationReadChange>(NOTIFICATIONS_READ, {
    detail: { id, readAt: new Date().toISOString() },
  }));
}

export function notificationLabel(notification: NotificationItem): string {
  const actor = notification.data.actor_name ?? t('Someone');
  switch (notification.type ?? notification.data.type) {
    case 'new_post': return t(':actor posted something new.', { actor });
    case 'post_reaction': return t(':actor reacted to your post.', { actor });
    case 'post_comment': return notification.data.url?.startsWith('/events?') ? t(':actor commented on your event upload.', { actor }) : t(':actor commented on your post.', { actor });
    case 'follow_request': return t(':actor sent a follow request.', { actor });
    case 'follow_accepted': return t(':actor accepted your follow request.', { actor });
    case 'co_author_invite': return t(':actor invited you to co-author.', { actor });
    case 'co_author_invite_accepted': return t(':actor accepted a co-author invite.', { actor });
    case 'favorite': switch (notification.data.item_type) {
      case 'post': return t(':actor saved your post.', { actor });
      case 'photo': return t(':actor saved your photo.', { actor });
      case 'video': return t(':actor saved your video.', { actor });
      case 'story': return t(':actor saved your story.', { actor });
      default: return t(':actor saved something you shared.', { actor });
    }
    case 'abuse_report': return t('A new abuse report was filed.');
    default: return t('New notification.');
  }
}

export function notificationDate(value: string | null): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  return new Intl.DateTimeFormat(formatLocale(), { dateStyle: 'short', timeStyle: 'short' }).format(date);
}
