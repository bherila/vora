import { useState } from 'react';
import { createRoot } from 'react-dom/client';

import { READING_PAGE_WIDTH } from '@/components/page-width';
import { Button } from '@/components/ui/button';
import { t, tc } from '@/lib/i18n';

import { NotificationList } from './NotificationList';
import { useNotifications } from './useNotifications';

export function NotificationsPage() {
  const [page, setPage] = useState(1);
  const inbox = useNotifications(page);

  return (
    <main className={`${READING_PAGE_WIDTH} space-y-6 px-4 py-8`}>
      <header className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">{t('Notifications')}</h1>
          <p className="text-sm text-muted-foreground">{t('Your recent and earlier notifications.')}</p>
        </div>
        <Button type="button" variant="outline" disabled={inbox.loading || inbox.pending !== null} onClick={() => void inbox.markRead(null)}>
          {inbox.pending === 'all' ? t('Saving…') : t('Mark all read')}
        </Button>
      </header>
      {inbox.loadError && <div role="alert" className="space-y-2"><p>{inbox.loadError}</p><Button type="button" variant="outline" onClick={inbox.retry}>{t('Retry')}</Button></div>}
      {inbox.actionError && <p role="alert">{inbox.actionError}</p>}
      {inbox.loading ? <p role="status">{t('Loading notifications…')}</p> : inbox.items.length === 0 && !inbox.loadError ? (
        <p className="text-muted-foreground">{t('No notifications on this page.')}</p>
      ) : <NotificationList items={inbox.items} pending={inbox.pending} markRead={inbox.markRead} />}
      {(inbox.meta || page > 1) && (
        <nav aria-label={t('Notification pages')} className="flex flex-wrap items-center justify-between gap-3">
          <Button type="button" variant="outline" disabled={inbox.loading || inbox.pending !== null || page <= 1} onClick={() => setPage(page - 1)}>{t('Previous')}</Button>
          <p className="text-sm text-muted-foreground" aria-live="polite">{t('Page :page', { page })}{inbox.meta && <>{' '}{tc('of :pages · :count notifications', inbox.meta.total, { pages: inbox.meta.last_page })}</>}</p>
          <Button type="button" variant="outline" disabled={inbox.loading || inbox.pending !== null || !inbox.meta?.has_more} onClick={() => setPage(page + 1)}>{t('Next')}</Button>
        </nav>
      )}
    </main>
  );
}

const element = document.getElementById('notifications-page');
if (element) createRoot(element).render(<NotificationsPage />);
