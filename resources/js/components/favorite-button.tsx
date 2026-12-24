import { Heart } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

type FavoritableType = 'media' | 'story' | 'post' | 'user' | 'character';

/** A favorite's state and its toggle, for a page that shows the button in more than one place. */
export interface FavoriteToggleState {
  favorited: boolean;
  busy: boolean;
  toggle: () => void;
}

/**
 * Optimistic: it flips immediately and rolls back on error. The server
 * enforces that you can only favorite what you can see, so a 403 simply
 * reverts the toggle.
 */
export function useFavoriteToggle(type: FavoritableType, id: number, initialFavorited: boolean): FavoriteToggleState {
  const [favorited, setFavorited] = useState(initialFavorited);
  const [busy, setBusy] = useState(false);

  const toggle = async (): Promise<void> => {
    if (busy) return;
    const next = !favorited;
    setBusy(true);
    setFavorited(next);
    try {
      if (next) {
        await fetchWrapper.post('/api/favorites', { type, id });
      } else {
        await fetchWrapper.delete('/api/favorites', { type, id });
      }
    } catch (err) {
      setFavorited(!next);
      toast.error(typeof err === 'string' ? err : next ? t('Couldn’t add the favorite. Try again.') : t('Couldn’t remove the favorite. Try again.'));
    } finally {
      setBusy(false);
    }
  };

  return { favorited, busy, toggle: () => void toggle() };
}

interface FavoriteButtonProps {
  type: FavoritableType;
  id: number;
  initialFavorited: boolean;
  className?: string;
  /** Classes for the visible label, e.g. to show only the heart on a phone; the button keeps its name. */
  labelClassName?: string;
  /** State owned by the page, so every copy of the button agrees; otherwise the button keeps its own. */
  state?: FavoriteToggleState;
}

/** Favorite toggle for any favoritable item. Never called Save: Save keeps a private copy in the Library. */
export function FavoriteButton({ type, id, initialFavorited, className, labelClassName, state }: FavoriteButtonProps) {
  const own = useFavoriteToggle(type, id, initialFavorited);
  const { favorited, busy, toggle } = state ?? own;

  return (
    <Button
      type="button"
      variant="outline"
      size="sm"
      disabled={busy}
      aria-pressed={favorited}
      onClick={toggle}
      className={cn(favorited && 'border-rose-300 dark:border-rose-800', className)}
    >
      <Heart aria-hidden="true" className={cn('h-4 w-4', favorited && 'fill-current text-rose-600 dark:text-rose-400')} />
      <span className={labelClassName}>{favorited ? t('Favorited') : t('Favorite')}</span>
    </Button>
  );
}
