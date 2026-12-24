import { useEffect, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { loadInterests, persistRatings, setInterestInheritance } from '@/interests/api';
import { InterestRatingList, type RatableInterest } from '@/interests/interest-rating-list';
import { t, tc } from '@/lib/i18n';

interface CharacterInterestsEditorProps {
  characterId: number;
  initialInherit: boolean;
  onInheritChange?: (inherit: boolean) => void;
}

interface RatingSnapshot {
  id: number;
  level: number;
}

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : t('Request failed.');
}

/**
 * Collapsible per-character interest editor. A character inherits the owner's
 * profile interests by default; switching to "Set custom interests" reveals the
 * rating sliders. Switching back to inherit deletes the overrides immediately
 * but snapshots them in memory so the change can be undone.
 */
export function CharacterInterestsEditor({ characterId, initialInherit, onInheritChange }: CharacterInterestsEditorProps) {
  const [open, setOpen] = useState(false);
  const [loaded, setLoaded] = useState(false);
  const [loading, setLoading] = useState(false);
  const [inherit, setInherit] = useState(initialInherit);
  const [interests, setInterests] = useState<RatableInterest[]>([]);
  const [busy, setBusy] = useState(false);
  // Number of slider saves currently in flight. The inherit toggle is blocked
  // while > 0 so a save that resolves after the inherit delete can't recreate
  // the override and flip the character back to custom.
  const [pendingSaves, setPendingSaves] = useState(0);
  const [undoSnapshot, setUndoSnapshot] = useState<RatingSnapshot[] | null>(null);

  const applyInherit = (value: boolean): void => {
    setInherit(value);
    onInheritChange?.(value);
  };

  useEffect(() => {
    if (!open || loaded) {
      return;
    }

    let active = true;
    const load = async (): Promise<void> => {
      setLoading(true);
      try {
        const { interests: loaded, inherit: loadedInherit } = await loadInterests(characterId);
        if (active) {
          setInterests(loaded);
          setInherit(loadedInherit);
          setLoaded(true);
        }
      } catch (err) {
        toast.error(getErrorMessage(err));
      } finally {
        if (active) {
          setLoading(false);
        }
      }
    };

    void load();

    return () => {
      active = false;
    };
  }, [open, loaded, characterId]);

  const handleSave = async (interestId: number, level: number): Promise<void> => {
    setPendingSaves((count) => count + 1);
    try {
      await persistRatings(characterId, [{ interest_id: interestId, level }]);
      setInterests((current) => current.map((item) => (item.id === interestId ? { ...item, rating: level } : item)));
      applyInherit(false);
    } catch (err) {
      toast.error(getErrorMessage(err));
      throw err; // let the list keep the row pending for retry
    } finally {
      setPendingSaves((count) => count - 1);
    }
  };

  const handleClear = async (interestId: number): Promise<void> => {
    setPendingSaves((count) => count + 1);
    try {
      await persistRatings(characterId, [{ interest_id: interestId, level: null }]);
      setInterests((current) => current.map((item) => (item.id === interestId ? { ...item, rating: null } : item)));
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setPendingSaves((count) => count - 1);
    }
  };

  const switchToInherit = async (): Promise<void> => {
    const snapshot: RatingSnapshot[] = interests
      .filter((item) => item.rating !== null)
      .map((item) => ({ id: item.id, level: item.rating as number }));

    setBusy(true);
    try {
      await setInterestInheritance(characterId, true);
      setInterests((current) => current.map((item) => ({ ...item, rating: null })));
      setUndoSnapshot(snapshot.length > 0 ? snapshot : null);
      applyInherit(true);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const switchToOverride = async (): Promise<void> => {
    setBusy(true);
    try {
      await setInterestInheritance(characterId, false);
      setUndoSnapshot(null);
      applyInherit(false);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const undoInherit = async (): Promise<void> => {
    if (!undoSnapshot) {
      return;
    }

    setBusy(true);
    try {
      // Restoring the snapshot in one batch request also flips the character
      // back to override mode server-side.
      await persistRatings(characterId, undoSnapshot.map(({ id, level }) => ({ interest_id: id, level })));
      setInterests((current) => current.map((item) => {
        const restored = undoSnapshot.find((entry) => entry.id === item.id);
        return restored ? { ...item, rating: restored.level } : item;
      }));
      setUndoSnapshot(null);
      applyInherit(false);
      toast.success(t('Restored custom interests.'));
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-3">
      <Button type="button" variant="secondary" size="sm" onClick={() => setOpen((value) => !value)}>
        {open ? t('Hide interests') : t('Manage interests')}
      </Button>

      {open && (
        <div className="space-y-3 rounded-md border border-border p-3">
          <div className="flex flex-wrap items-center gap-2">
            <Button
              type="button"
              size="sm"
              variant={inherit ? 'default' : 'outline'}
              // Wait for the GET so switchToInherit snapshots real ratings (not an
              // empty list), and block while a slider save is in flight so it
              // can't resolve after the delete and recreate the override.
              disabled={busy || inherit || !loaded || pendingSaves > 0}
              // Keep focus on any active slider so its blur-save cannot race the
              // delete and recreate the override we are clearing.
              onMouseDown={(event) => event.preventDefault()}
              onClick={() => void switchToInherit()}
            >
              {t('Inherit from my profile')}
            </Button>
            <Button
              type="button"
              size="sm"
              variant={inherit ? 'outline' : 'default'}
              disabled={busy || !inherit || !loaded}
              onClick={() => void switchToOverride()}
            >
              {t('Set custom interests')}
            </Button>
          </div>

          {inherit ? (
            <div className="flex flex-wrap items-center gap-3 text-sm text-muted-foreground">
              <span>{t('This character uses your profile interests.')}</span>
              {undoSnapshot && (
                <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => void undoInherit()}>
                  {tc('Undo (restore :count custom rating)|Undo (restore :count custom ratings)', undoSnapshot.length)}
                </Button>
              )}
            </div>
          ) : loading && !loaded ? (
            <p className="text-sm text-muted-foreground">{t('Loading interests…')}</p>
          ) : (
            <InterestRatingList interests={interests} onSave={handleSave} onClear={handleClear} />
          )}
        </div>
      )}
    </div>
  );
}
