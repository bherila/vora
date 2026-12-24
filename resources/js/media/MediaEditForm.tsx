import { type FormEvent, type ReactNode, useEffect, useState } from 'react';
import { toast } from 'sonner';

import { AudienceField } from '@/community/AudienceField';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import type { EditableMedia, MediaItem } from '@/media/types';

interface MediaEditFormProps {
  mediaId: number;
  editable: EditableMedia;
  /** Called with the saved item once the PATCH succeeds; the form stays disabled. */
  onSaved: (updated: MediaItem) => void;
  /** Reports whether any field differs from the saved values. */
  onDirtyChange?: ((dirty: boolean) => void) | undefined;
  /** Reports while a save is in flight. */
  onSavingChange?: ((saving: boolean) => void) | undefined;
  /** Rendered beside Save (for example a Cancel link). */
  secondaryAction?: ReactNode;
}

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : err instanceof Error ? err.message : t('Request failed.');
}

function sameIds(a: readonly number[], b: readonly number[]): boolean {
  if (a.length !== b.length) return false;
  const sortedA = [...a].sort((x, y) => x - y);
  const sortedB = [...b].sort((x, y) => x - y);
  return sortedA.every((id, index) => id === sortedB[index]);
}

/**
 * The single-item media editor: title, character, and (when no character is
 * attached) the item's own audience and discovery listing. Character media
 * inherits the character's privacy, so those fields are hidden while one is
 * attached or selected. Saves through PATCH /api/media/{id}.
 */
export function MediaEditForm({ mediaId, editable, onSaved, onDirtyChange, onSavingChange, secondaryAction }: MediaEditFormProps) {
  const initialTitle = editable.title ?? '';
  const initialCharacterId = editable.character_id === null ? '' : String(editable.character_id);
  const [title, setTitle] = useState(initialTitle);
  const [characterId, setCharacterId] = useState(initialCharacterId);
  const [audience, setAudience] = useState(editable.audience);
  const [audienceUserIds, setAudienceUserIds] = useState<number[]>(editable.audience_user_ids);
  const [discoverable, setDiscoverable] = useState(editable.discoverable);
  const [saving, setSaving] = useState(false);

  const dirty = title !== initialTitle
    || characterId !== initialCharacterId
    || audience !== editable.audience
    || !sameIds(audienceUserIds, editable.audience_user_ids)
    || discoverable !== editable.discoverable;

  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  useEffect(() => { onSavingChange?.(saving); }, [saving, onSavingChange]);

  const save = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
    event.preventDefault();
    if (saving) return;

    const payload: Record<string, unknown> = {
      title: title.trim() === '' ? null : title.trim(),
    };
    if (characterId !== '') {
      payload.character_id = Number(characterId);
    } else if (editable.character_id !== null) {
      payload.character_id = null;
    } else {
      payload.audience = audience;
      payload.audience_user_ids = audience === 'specific' ? audienceUserIds : [];
      payload.discoverable = discoverable;
    }

    setSaving(true);
    try {
      const response = await fetchWrapper.patch(`/api/media/${mediaId}`, payload) as { data: MediaItem };
      // The form stays disabled: the caller leaves the page once it is saved.
      onSaved(response.data);
    } catch (err) {
      setSaving(false);
      toast.error(getErrorMessage(err));
    }
  };

  return (
    <form className="space-y-4" onSubmit={(event) => void save(event)}>
      <div className="space-y-1">
        <Label htmlFor="edit-media-title">{t('Title')}</Label>
        <Input
          id="edit-media-title"
          value={title}
          onChange={(event) => setTitle(event.target.value)}
          disabled={saving}
          maxLength={255}
        />
      </div>
      {editable.characters.length > 0 && (
        <label className="grid gap-1 text-sm">
          <span>{t('Character')}</span>
          <select
            value={characterId}
            onChange={(event) => setCharacterId(event.target.value)}
            disabled={saving}
            className="w-full rounded-md border border-input bg-background px-3 py-2"
          >
            <option value="">{t('No character')}</option>
            {editable.characters.map((character) => (
              <option key={character.id} value={character.id}>{character.display_name}</option>
            ))}
          </select>
        </label>
      )}
      {characterId !== '' ? (
        <p className="text-sm text-muted-foreground">{t('Privacy follows the selected character.')}</p>
      ) : editable.character_id !== null ? (
        <p className="text-sm text-muted-foreground">{t('Detaching the character. Save, then edit again to set this item’s own privacy.')}</p>
      ) : (
        <>
          <AudienceField
            audience={audience}
            onAudienceChange={setAudience}
            selectedUserIds={audienceUserIds}
            onSelectedUserIdsChange={setAudienceUserIds}
            disabled={saving}
            specificRelationship="mutuals"
            offerOnlyMe
          />
          <label className="flex items-start gap-2 text-sm">
            <input
              type="checkbox"
              checked={discoverable}
              onChange={(event) => setDiscoverable(event.target.checked)}
              disabled={saving}
              className="mt-0.5"
            />
            <span>{t('List in discovery — otherwise only people with the link can find it.')}</span>
          </label>
        </>
      )}
      <div className="flex flex-wrap items-center justify-end gap-2">
        {secondaryAction}
        <Button type="submit" disabled={saving}>
          {saving ? t('Saving…') : t('Save changes')}
        </Button>
      </div>
    </form>
  );
}
