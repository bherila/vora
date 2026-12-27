import { lazy, Suspense, useState } from 'react';

import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

const Player = lazy(() => import('@/media/HlsVideoPlayer').then(({ HlsVideoPlayer }) => ({ default: HlsVideoPlayer })));

export function PrivatePlayer({ src }: { src: string }) {
  const [state, setState] = useState<'idle' | 'playing' | 'failed'>('idle');
  if (state === 'playing') return <Suspense fallback={t('Loading video…')}>
    <Player src={src} onError={() => setState('failed')} className="max-h-80 w-full" />
  </Suspense>;
  return <Button variant="secondary" size="sm" onClick={() => setState('playing')}>{state === 'failed' ? t('Video not ready. Retry') : t('Play video')}</Button>;
}
