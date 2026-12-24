import { Sun, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';

import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { ScreenWakeState } from '@/media/useScreenWakeLock';

type Shown = 'held' | 'not-held';

interface UploadWakeStatusProps {
  /** From useScreenWakeLock while upload or Submit work runs. */
  state: ScreenWakeState;
  compact: boolean;
}

function shownFor(state: ScreenWakeState): Shown | null {
  if (state === 'held') return 'held';
  return state === 'unavailable' || state === 'released' ? 'not-held' : null;
}

/**
 * Whether the screen stays awake while files upload, beside batch progress.
 * A pending request keeps the last message, so a failure never flashes while
 * the browser decides, and the polite live region only speaks real changes.
 */
export function UploadWakeStatus({ state, compact }: UploadWakeStatusProps) {
  const current = shownFor(state);
  const [last, setLast] = useState<Shown | null>(current);
  useEffect(() => { if (current !== null) setLast(current); }, [current]);
  const shown = current ?? last;

  return <p role="status" aria-live="polite" className={cn('flex items-start gap-1.5', compact ? 'text-xs' : 'px-1 text-[13px]', shown === 'held' ? 'text-muted-foreground' : 'text-foreground')}>
    {shown === 'held' && <><Sun aria-hidden="true" className="mt-px size-3.5 flex-none" strokeWidth={2.2} />{t('Keeping screen awake')}</>}
    {shown === 'not-held' && <><TriangleAlert aria-hidden="true" className="mt-px size-3.5 flex-none" strokeWidth={2.2} />{compact ? t('Keep Vora open and your screen awake. Uploads may pause if you lock your phone.') : t('Keep Vora open and your screen awake. Uploads may pause if you lock your device.')}</>}
  </p>;
}
