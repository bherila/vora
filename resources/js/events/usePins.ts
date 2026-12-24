import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

/** Matches the server's limit, which is the one that counts. */
export const MAX_PINS = 6;

type Change =
  | { action: 'pin' | 'unpin'; event: string; items: EventMediaItem[] }
  | { action: 'reorder'; event: string; ulid: string; by: -1 | 1 };

interface PinsResponse { data: EventMediaItem[] }

export interface EventPins {
  /** The selected Event's pinned items, in order; empty until they load. */
  items: EventMediaItem[];
  failed: boolean;
  isPinned: (item: EventMediaItem) => boolean;
  /** Whether this many more would pass the limit, as far as this page knows. */
  exceeds: (eventUlid: string, adding: number) => boolean;
  /** Resolves true once the server has confirmed the change. */
  setPinned: (eventUlid: string, items: EventMediaItem[], pinned: boolean) => Promise<boolean>;
  /** Swaps a pinned item with its neighbour. */
  move: (ulid: string, by: -1 | 1) => Promise<boolean>;
  reload: () => void;
}

const FAILURES: Record<Change['action'], string> = {
  pin: t('Couldn’t pin. Try again.'),
  unpin: t('Couldn’t unpin. Try again.'),
  reorder: t('Couldn’t change the order. Try again.'),
};
const NONE: EventMediaItem[] = [];

/** Whether attendees can see the item, which is what makes it one that can be pinned. */
export function isPublished(item: EventMediaItem): boolean {
  return item.upload_status === 'ready' && !item.review && !item.under_review && !item.gallery_hidden;
}

/** The pins as they are after a change; the same list when it changes nothing. */
function apply(pins: EventMediaItem[], change: Change): EventMediaItem[] {
  if (change.action === 'reorder') {
    const from = pins.findIndex((pin) => pin.ulid === change.ulid);
    const moved = pins[from];
    const neighbour = pins[from + change.by];
    if (!moved || !neighbour) return pins;
    const next = [...pins];
    next[from] = neighbour;
    next[from + change.by] = moved;
    return next;
  }
  if (change.action === 'unpin') return pins.filter((pin) => !change.items.some((item) => item.ulid === pin.ulid));
  const added = change.items.filter((item) => !pins.some((pin) => pin.ulid === item.ulid));
  return added.length > 0 ? [...pins, ...added] : pins;
}

/**
 * The pins of the Event being browsed. Changes are optimistic: the page shows
 * what the server last confirmed with the waiting changes on top, so one that
 * is refused simply drops out. They are sent one at a time, in the order they
 * were made, so the last press is the one that counts. The server decides who
 * may pin; this page only hides the controls from everyone else.
 */
export function usePins(eventUlid: string, enabled: boolean, revision: number): EventPins {
  const [confirmed, setConfirmed] = useState<ReadonlyMap<string, EventMediaItem[]>>(() => new Map());
  // What the server confirmed for single items since their listing was loaded.
  const [changed, setChanged] = useState<ReadonlyMap<string, boolean>>(() => new Map());
  const [waiting, setWaiting] = useState<readonly Change[]>([]);
  const [failed, setFailed] = useState(false);
  const [attempt, setAttempt] = useState(0);
  // The queue reads these between renders.
  const queue = useRef<Array<{ change: Change; settle: (saved: boolean) => void }>>([]);
  const known = useRef(confirmed);
  const sending = useRef(false);
  const isWaiting = (event: string): boolean => queue.current.some(({ change }) => change.event === event);
  const reload = useCallback(() => setAttempt((value) => value + 1), []);
  const confirm = (event: string, items: EventMediaItem[]): void => {
    known.current = new Map(known.current).set(event, items);
    setConfirmed(known.current);
  };

  useEffect(() => { setChanged(new Map()); }, [revision]);
  useEffect(() => {
    setFailed(false);
    if (!eventUlid || !enabled) return;
    let active = true;
    void Promise.resolve()
      .then(() => fetchWrapper.get(`/api/events/${encodeURIComponent(eventUlid)}/pins`) as Promise<PinsResponse>)
      // While changes are being sent the listing may predate one; another follows the last one.
      .then(({ data }) => { if (active && !isWaiting(eventUlid)) confirm(eventUlid, data); })
      .catch(() => { if (active) setFailed(true); });
    return () => { active = false; };
  }, [eventUlid, enabled, revision, attempt]);

  const sendAll = async (): Promise<void> => {
    sending.current = true;
    for (let entry = queue.current[0]; entry; entry = queue.current[0]) {
      const { change, settle } = entry;
      let saved = false;
      try {
        const pins = known.current.get(change.event) ?? NONE;
        const files = (change.action === 'reorder' ? apply(pins, change) : change.items).map((item) => item.ulid);
        const { data } = await (fetchWrapper.post(`/api/admin/events/${encodeURIComponent(change.event)}/pins`, { action: change.action, files }) as Promise<PinsResponse>);
        confirm(change.event, data);
        if (change.action !== 'reorder') setChanged((now) => new Map([...now, ...files.map((ulid): [string, boolean] => [ulid, change.action === 'pin'])]));
        saved = true;
      } catch (error) {
        toast.error(typeof error === 'string' ? error : FAILURES[change.action]);
      }
      queue.current = queue.current.slice(1);
      setWaiting(queue.current.map(({ change: next }) => next));
      settle(saved);
      // Replaces any listing still under way, which may predate the change.
      if (!isWaiting(change.event)) reload();
    }
    sending.current = false;
  };
  const send = (change: Change): Promise<boolean> => new Promise((settle) => {
    queue.current = [...queue.current, { change, settle }];
    setWaiting(queue.current.map(({ change: next }) => next));
    if (!sending.current) void sendAll();
  });

  const listed = confirmed.get(eventUlid);
  const items = useMemo(
    () => listed ? waiting.filter((change) => change.event === eventUlid).reduce(apply, listed) : NONE,
    [listed, waiting, eventUlid],
  );

  return {
    items,
    failed: failed && !listed,
    reload,
    isPinned: (item) => {
      if (listed && item.event?.ulid === eventUlid) {
        if (items.some((pin) => pin.ulid === item.ulid)) return true;
        // The list leaves out what attendees cannot see, such as a pin under
        // review, and what this viewer hid from their own view.
        if (isPublished(item) && !item.viewer_hidden) return false;
      }
      const latest = [...waiting].reverse().find((change) => change.action !== 'reorder' && change.items.some(({ ulid }) => ulid === item.ulid));
      return latest ? latest.action === 'pin' : changed.get(item.ulid) ?? !!item.pinned;
    },
    exceeds: (event, adding) => !!listed && event === eventUlid && items.length + adding > MAX_PINS,
    setPinned: (event, changing, pinned) => send({ action: pinned ? 'pin' : 'unpin', event, items: changing }),
    move: (ulid, by) => items.length > 0 && apply(items, { action: 'reorder', event: eventUlid, ulid, by }) !== items
      ? send({ action: 'reorder', event: eventUlid, ulid, by })
      : Promise.resolve(false),
  };
}
