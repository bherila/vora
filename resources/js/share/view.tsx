import { useState } from 'react';
import { createRoot } from 'react-dom/client';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { readInitialData } from '@/initialData';
import { formatLocale, t } from '@/lib/i18n';
import { type BorderCrop, CroppedImage } from '@/media/CroppedImage';
import { HlsVideoPlayer } from '@/media/HlsVideoPlayer';
import { withLivePlayback } from '@/media/LivePhotoView';
import type { LiveStatus } from '@/media/types';
import { safeSameOriginUrl } from '@/security/dom-url';

export interface SharedItem {
  title: string | null;
  byline: string | null;
  type: string;
  image_url: string | null;
  poster_url: string | null;
  hls_url: string | null;
  thumbnails_url?: string | null;
  live?: LiveStatus | null;
  /** The picture inside the photo's solid border, when photo borders are on. */
  display_crop?: BorderCrop | null;
  expires_at: string;
}

interface SharedMediaPageProps {
  share: SharedItem;
}

/**
 * The page behind a public share link: one item, read-only, no account. The
 * server has already checked the link; every file request checks it again.
 */
export function SharedMediaPage({ share }: SharedMediaPageProps) {
  const [videoFailed, setVideoFailed] = useState(false);
  const imageUrl = share.image_url !== null ? safeSameOriginUrl(share.image_url) : null;
  const live = share.live ? { ...share.live, master_url: safeSameOriginUrl(share.live.master_url) } : null;
  const expires = new Date(share.expires_at).toLocaleDateString(formatLocale(), { dateStyle: 'medium' });
  const title = share.title || t('Shared media');

  return (
    <main className={`${BROWSING_PAGE_WIDTH} space-y-3 px-4 py-6`} data-test="share-view">
      <header className="space-y-1">
        <h1 className="text-xl font-semibold">{title}</h1>
        {share.byline && <p className="text-sm text-muted-foreground">{t('Shared from :byline', { byline: share.byline })}</p>}
      </header>
      <div className="flex max-h-[78svh] items-center justify-center overflow-hidden rounded-md bg-muted">
        {share.hls_url !== null ? (
          videoFailed ? (
            <p role="alert" className="p-6 text-sm text-muted-foreground">{t('This video cannot be played right now.')}</p>
          ) : (
            <HlsVideoPlayer src={share.hls_url} thumbnailsUrl={share.thumbnails_url} className="max-h-[78svh] w-full" onError={() => setVideoFailed(true)} />
          )
        ) : imageUrl !== null ? (
          withLivePlayback(share.display_crop
            ? <CroppedImage src={imageUrl} alt={title} crop={share.display_crop} className="max-h-[78svh] w-full" />
            : <img src={imageUrl} alt={title} className="mx-auto max-h-[78svh] w-auto object-contain" />, live)
        ) : (
          <p className="p-6 text-sm text-muted-foreground">{t('This item cannot be shown.')}</p>
        )}
      </div>
      <p className="text-xs text-muted-foreground">{t('This link works until :expires unless it is turned off sooner.', { expires })}</p>
    </main>
  );
}

const mountEl = document.getElementById('share-view');
const initial = readInitialData<{ share?: SharedItem }>().share;
if (mountEl && initial) {
  createRoot(mountEl).render(<SharedMediaPage share={initial} />);
}
