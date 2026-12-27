import { ArrowUp } from 'lucide-react';
import { type RefObject, useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { prefersReducedMotion } from '@/lib/utils';

interface GalleryBackToTopProps {
  heading: RefObject<HTMLHeadingElement | null>;
}

/** Stick to the viewport until the last row, then leave that row's controls clear. */
export function GalleryBackToTop({ heading }: GalleryBackToTopProps) {
  const [visible, setVisible] = useState(false);
  useEffect(() => {
    const update = (): void => setVisible(window.scrollY > window.innerHeight);
    update();
    window.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update);
    return () => {
      window.removeEventListener('scroll', update);
      window.removeEventListener('resize', update);
    };
  }, []);

  const backToTop = (): void => {
    heading.current?.focus({ preventScroll: true });
    window.scrollTo({ top: 0, behavior: prefersReducedMotion() ? 'instant' : 'smooth' });
  };

  // Reserve the same space before restoring scroll, even at the very end.
  return <div className="pointer-events-none sticky bottom-0 z-20 flex justify-end px-3 pb-[calc(1rem+env(safe-area-inset-bottom))]">
    <div className="h-11">
      {visible && <Button type="button" size="icon" className="pointer-events-auto size-11 rounded-full shadow-lg" aria-label={t('Back to top')} title={t('Back to top')} onClick={backToTop}>
        <ArrowUp className="size-5" aria-hidden="true" />
      </Button>}
    </div>
  </div>;
}
