import { Heart } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { cn } from '@/lib/utils';

type FavoritableType = 'media' | 'story' | 'post' | 'user' | 'character';

interface FavoriteButtonProps {
  type: FavoritableType;
  id: number;
  initialFavorited: boolean;
  className?: string;
  /** Classes for the visible label, e.g. to show only the heart on a phone; the button keeps its name. */
  labelClassName?: string;
}

/**
 * Favorite toggle for any favoritable item. Never called Save: Save keeps a
 * private copy in the Library. Optimistic: it flips immediately
 * and rolls back on error. The server enforces that you can only favorite what
 * you can see, so a 403 simply reverts the toggle.
 */
export function FavoriteButton({ type, id, initialFavorited, className, labelClassName }: FavoriteButtonProps) {
  const [favorited, setFavorited] = useState(initialFavorited);
  const [busy, setBusy] = useState(false);

  const toggle = async (): Promise<void> => {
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
      toast.error(typeof err === 'string' ? err : next ? 'Couldn’t add the favorite. Try again.' : 'Couldn’t remove the favorite. Try again.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Button
      type="button"
      variant="outline"
      size="sm"
      disabled={busy}
      aria-pressed={favorited}
      onClick={() => void toggle()}
      className={cn(favorited && 'border-rose-300 dark:border-rose-800', className)}
    >
      <Heart aria-hidden="true" className={cn('h-4 w-4', favorited && 'fill-current text-rose-600 dark:text-rose-400')} />
      <span className={labelClassName}>{favorited ? 'Favorited' : 'Favorite'}</span>
    </Button>
  );
}
