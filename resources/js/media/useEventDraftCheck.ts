import { useEffect, useState } from 'react';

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

async function checkDrafts(event: string, ulids: string[], signal: AbortSignal): Promise<Set<string>> {
  const found = new Set<string>();
  for (let start = 0; start < ulids.length; start += 100) {
    const body = { destination: { kind: 'event', ulid: event }, draft_ulids: ulids.slice(start, start + 100) };
    const result = await withRetries(() => postUpload<{ already_in_event: string[] }>('/api/uploads/duplicates', body, signal, 15_000), signal);
    if (!Array.isArray(result.already_in_event)) throw new Error('Could not check event uploads.');
    for (const id of result.already_in_event) found.add(id);
  }
  return found;
}

/** Only project skips onto the current view. Switching back recovers the
 * same drafts immediately. The final Submit always rechecks under lock. */
export function useEventDraftCheck(tiles: GridTile[], event: string | undefined, busy: boolean) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<{ key: string; found: Set<string> | null }>();
  const ids = event && !busy ? [...new Set(tiles.map((tile) => draftToCheck(tile, event)).filter((id): id is string => !!id))] : [];
  const list = ids.join(',');
  const key = list ? `${event}:${attempt}:${list}` : '';
  useEffect(() => {
    if (!key || !event) return;
    const controller = new AbortController();
    const finish = (found: Set<string> | null): void => {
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
    if (!alreadyThere(tile) && !(id && found?.has(id))) return tile;
    return { ...tile, status: 'skipped', skip: { kind: 'in_event' } };
  });
  return { display, checking, failed, retry: () => setAttempt((n) => n + 1) };
}
