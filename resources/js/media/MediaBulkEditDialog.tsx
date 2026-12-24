import { useState } from 'react';
import { toast } from 'sonner';

import { AudienceField } from '@/community/AudienceField';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';
import type { Audience, MediaItem } from '@/media/types';
import type { CharacterOption } from '@/media/uploadDestination';

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : err instanceof Error ? err.message : t('Request failed.');
}

interface MediaBulkEditDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** The selected owner media; persona media keeps its persona's privacy. */
  items: MediaItem[];
  characters: Pick<CharacterOption, 'id' | 'display_name'>[];
  /** Called after any change is saved, to clear the selection and reload. */
  onChanged: () => void;
}

/**
 * Bulk edit for the owner's profile media: move items to a persona or back to
 * the account, change who can see them, or delete them. Shared by the profile
 * Media tab and the Library's Profile media view.
 */
export function MediaBulkEditDialog({ open, onOpenChange, items, characters, onChanged }: MediaBulkEditDialogProps) {
  const [characterId, setCharacterId] = useState('');
  const [audience, setAudience] = useState<Audience>('everyone');
  const [audienceUserIds, setAudienceUserIds] = useState<number[]>([]);
  const [discoverable, setDiscoverable] = useState(true);
  const [busy, setBusy] = useState(false);

  const ids = items.map((item) => item.id);
  const hasPersonaMedia = items.some((item) => item.character_id !== null);
  const onlyMe = audience === 'specific' && audienceUserIds.length === 0;

  const finish = (message: string): void => {
    toast.success(message);
    onOpenChange(false);
    onChanged();
  };

  const update = async (payload: Record<string, unknown>, message: string): Promise<void> => {
    setBusy(true);
    try {
      await fetchWrapper.patch('/api/media/bulk', { media_ids: ids, ...payload });
      finish(message);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (): Promise<void> => {
    if (!window.confirm(tc('Delete :count selected item? They will be hidden from your profile and retained for admin recovery.|Delete :count selected items? They will be hidden from your profile and retained for admin recovery.', ids.length))) {
      return;
    }
    setBusy(true);
    try {
      await fetchWrapper.delete('/api/media/bulk', { media_ids: ids });
      finish(t('Selected media deleted.'));
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!busy) onOpenChange(next); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{tc('Edit :count selected', ids.length)}</DialogTitle>
          <DialogDescription>{t('Move them to a persona, change who can see them, or delete them.')}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-5">
          {characters.length > 0 && (
            <div className="grid gap-2">
              <label htmlFor="bulk-media-persona" className="text-sm font-medium">{t('Persona')}</label>
              <select
                id="bulk-media-persona"
                value={characterId}
                onChange={(event) => setCharacterId(event.target.value)}
                disabled={busy}
                className="h-9 rounded-md border border-input bg-background px-2 text-sm"
              >
                <option value="">{t('Choose persona')}</option>
                {characters.map((character) => (
                  <option key={character.id} value={character.id}>{character.display_name}</option>
                ))}
              </select>
              <p className="text-xs text-muted-foreground">{t('Media on a persona takes that persona’s privacy setting.')}</p>
              <div className="flex flex-wrap gap-2">
                <Button type="button" size="sm" disabled={busy || characterId === ''} onClick={() => void update({ action: 'assign_character', character_id: Number(characterId) }, t('Selected media moved to the persona.'))}>
                  {t('Move to persona')}
                </Button>
                <Button type="button" size="sm" variant="outline" disabled={busy || !hasPersonaMedia} onClick={() => void update({ action: 'clear_character' }, t('Selected media moved to your own profile.'))}>
                  {t('Move to my own profile')}
                </Button>
              </div>
            </div>
          )}

          <div className={`grid gap-2 ${characters.length > 0 ? 'border-t border-border pt-4' : ''}`}>
            <AudienceField
              audience={audience}
              onAudienceChange={setAudience}
              selectedUserIds={audienceUserIds}
              onSelectedUserIdsChange={setAudienceUserIds}
              disabled={busy || hasPersonaMedia}
              specificRelationship="mutuals"
              offerOnlyMe
            />
            {!onlyMe && (
              <label className="flex items-start gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={discoverable}
                  onChange={(event) => setDiscoverable(event.target.checked)}
                  disabled={busy || hasPersonaMedia}
                  className="mt-0.5"
                />
                <span>{t('Show in Explore')}</span>
              </label>
            )}
            {hasPersonaMedia && (
              <p className="text-xs text-muted-foreground">{t('Some selected items are on a persona and use its privacy setting. Move them to your own profile first, or change the persona’s privacy on its profile.')}</p>
            )}
            <div>
              <Button
                type="button"
                size="sm"
                disabled={busy || hasPersonaMedia}
                onClick={() => void update({
                  action: 'set_privacy',
                  audience,
                  audience_user_ids: audience === 'specific' ? audienceUserIds : [],
                  discoverable: discoverable && !onlyMe,
                }, t('Selected media privacy updated.'))}
              >
                {t('Apply privacy')}
              </Button>
            </div>
          </div>
        </div>
        <DialogFooter>
          <Button type="button" variant="destructive" onClick={() => void remove()} disabled={busy}>
            {t('Delete selected')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
