import { useEffect, useState } from 'react';

import { t } from '@/lib/i18n';
import { withRetries } from '@/media/upload';
import { postUpload } from '@/media/uploadRequest';
import type { GridTile } from '@/media/useUploadGrid';

/** Drafts checked at reserve in another event, or brought back from an
 * earlier session, may now overlap this event. Never discard their bytes. */
function draftToCheck(tile: GridTile, event: string): string | undefined {
  if (tile.status === 'uploaded' && tile.reservedEvent !== event) return tile.media?.ulid ?? undefined;
  if (tile.skip?.kind === 'duplicate' && tile.skip.match?.where === 'not_submitted' && tile.skip.match.reusable) {
    return tile.skip.match.ulid;
  }
  return undefined;
}

const alreadyThere = (tile: GridTile): boolean =>
  tile.skip?.kind === 'duplicate' && tile.skip.match?.where === 'event' && tile.skip.match.reusable;

interface DraftCheck {
  /** Drafts whose bytes are already in the Event. */
  already: Set<string>;
  /** Drafts the Event's capture-time rule refuses, with the server's reason. */
  outside: Map<string, string>;
}

interface DraftCheckResponse {
  already_in_event: string[];
  outside_window?: { ulid: string; message: string }[];
}

async function checkDrafts(event: string, ulids: string[], signal: AbortSignal): Promise<DraftCheck> {
  const found: DraftCheck = { already: new Set(), outside: new Map() };
  for (let start = 0; start < ulids.length; start += 100) {
    const body = { destination: { kind: 'event', ulid: event }, draft_ulids: ulids.slice(start, start + 100) };
    const result = await withRetries(() => postUpload<DraftCheckResponse>('/api/uploads/duplicates', body, signal, 15_000), signal);
    if (!Array.isArray(result.already_in_event)) throw new Error(t('Could not check event uploads.'));
    for (const id of result.already_in_event) found.already.add(id);
    for (const { ulid, message } of result.outside_window ?? []) found.outside.set(ulid, message);
  }
  return found;
}

/** Only project skips onto the current view: drafts already in the Event,
 * and drafts its capture-time rule refuses. Switching back recovers the
 * same drafts immediately. The final Submit always rechecks under lock. */
export function useEventDraftCheck(tiles: GridTile[], event: string | undefined, busy: boolean) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<{ key: string; found: DraftCheck | null }>();
  const ids = event && !busy ? [...new Set(tiles.map((tile) => draftToCheck(tile, event)).filter((id): id is string => !!id))] : [];
  const list = ids.join(',');
  const key = list ? `${event}:${attempt}:${list}` : '';
  useEffect(() => {
    if (!key || !event) return;
    const controller = new AbortController();
    const finish = (found: DraftCheck | null): void => {
      if (!controller.signal.aborted) setResult({ key, found });
    };
    void checkDrafts(event, list.split(','), controller.signal).then(finish, () => finish(null));
    return () => controller.abort();
  }, [event, key, list]);
  const found = result?.key === key ? result.found : undefined;
  const checking = !!key && found === undefined;
  const failed = found === null;
  const display = !event || busy ? tiles : tiles.map((tile): GridTile => {
    const id = draftToCheck(tile, event);
    if (alreadyThere(tile) || (id && found?.already.has(id))) return { ...tile, status: 'skipped', skip: { kind: 'in_event' } };
    const outside = id ? found?.outside.get(id) : undefined;
    return outside === undefined ? tile : { ...tile, status: 'skipped', skip: { kind: 'outside_window', message: outside } };
  });
  return { display, checking, failed, retry: () => setAttempt((n) => n + 1) };
}
