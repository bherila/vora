import { type MouseEvent, useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';

import { READING_PAGE_WIDTH } from '@/components/page-width';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { MediaEditForm } from '@/media/MediaEditForm';
import { MediaThumbnail } from '@/media/MediaGrid';
import type { MediaItem } from '@/media/types';

const DISCARD_PROMPT = t('Discard your unsaved changes to this media?');

interface MediaEditPageProps {
  /** Injectable navigation boundary for tests. */
  navigate?: (href: string) => void;
}

/**
 * Edit media as a page (/m/{ulid}/edit): title, character, and privacy for one
 * gallery item. It warns before leaving while a field has unsaved changes or a
 * save is in flight, and returns to the item once the save succeeds, as the
 * old dialog closed back onto it.
 */
export function MediaEditPage({ navigate = (href) => window.location.assign(href) }: MediaEditPageProps) {
  const [item] = useState<MediaItem | null>(() => readInitialData<{ mediaEdit?: MediaItem }>().mediaEdit ?? null);
  const [dirty, setDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const unsaved = dirty || saving;
  const unsavedRef = useRef(unsaved);
  // Set once leaving is intended (confirmed, or after a save), so neither guard
  // asks again on the way out.
  const leavingRef = useRef(false);

  useEffect(() => { unsavedRef.current = unsaved; }, [unsaved]);

  useEffect(() => {
    const guard = (event: BeforeUnloadEvent): void => {
      if (leavingRef.current || !unsavedRef.current) return;
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', guard);
    return () => window.removeEventListener('beforeunload', guard);
  }, []);

  // In-page links ask first, so leaving on purpose doesn't also hit the
  // browser's generic prompt.
  const confirmLeave = useCallback((event: MouseEvent<HTMLAnchorElement>): void => {
    if (leavingRef.current || !unsavedRef.current) return;
    if (window.confirm(DISCARD_PROMPT)) {
      leavingRef.current = true;
    } else {
      event.preventDefault();
    }
  }, []);

  if (!item?.editable) {
    return (
      <main className={`${READING_PAGE_WIDTH} px-4 py-8`}>
        <p role="alert" className="text-sm text-destructive">{t('This media could not be loaded. Reload the page to try again.')}</p>
      </main>
    );
  }

  const viewHref = `/m/${encodeURIComponent(item.ulid)}`;
  const name = item.title || item.original_filename || t('Untitled media');

  return (
    <main className={`${READING_PAGE_WIDTH} space-y-4 px-4 py-8`}>
      <a className="text-sm underline underline-offset-4" href={viewHref} onClick={confirmLeave}>
        {t('← Back')}
      </a>
      <Card>
        <CardHeader>
          <CardTitle><h1>{t('Edit media')}</h1></CardTitle>
          <CardDescription>{t('Fix the title, change its privacy, or attach a character.')}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-5">
          <div className="flex items-center gap-3">
            <div className="h-16 w-16 shrink-0 overflow-hidden rounded-md bg-muted">
              <MediaThumbnail item={item} />
            </div>
            <p className="min-w-0 truncate text-sm font-medium">{name}</p>
          </div>
          {(item.active_share_link_count ?? 0) > 0 && (
            <p className="text-sm">{tx('A public link is active. Anyone with the link can still open this item even if you choose Only me. <a>Manage public links</a>', { a: (text) => <a className="underline" href={viewHref} onClick={confirmLeave}>{text}</a> })}</p>
          )}
          <MediaEditForm
            mediaId={item.id}
            editable={item.editable}
            onDirtyChange={setDirty}
            onSavingChange={setSaving}
            onSaved={() => {
              leavingRef.current = true;
              navigate(viewHref);
            }}
            secondaryAction={(
              <a className="px-3 text-sm underline underline-offset-4" href={viewHref} onClick={confirmLeave}>{t('Cancel')}</a>
            )}
          />
        </CardContent>
      </Card>
      <Toaster position="top-right" richColors closeButton />
    </main>
  );
}

const mount = document.getElementById('media-edit');
if (mount) createRoot(mount).render(<MediaEditPage />);
