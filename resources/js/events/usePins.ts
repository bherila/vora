import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

/** Matches the server's limit, which is the one that counts. */
export const MAX_PINS = 6;

type PinAction = 'pin' | 'unpin' | 'reorder';

interface PinsResponse { data: EventMediaItem[] }

interface LoadedPins {
  event: string;
  items: EventMediaItem[];
}

export interface EventPins {
  /** The selected Event's pinned items, in order; empty until they load. */
  items: EventMediaItem[];
  failed: boolean;
  /** A change is on its way to the server; further changes wait for it. */
  busy: boolean;
  isPinned: (item: EventMediaItem) => boolean;
  /** Whether this many more would pass the limit, as far as this page knows. */
  exceeds: (eventUlid: string, adding: number) => boolean;
  /** Resolves true once the server has confirmed the change. */
  setPinned: (eventUlid: string, items: EventMediaItem[], pinned: boolean) => Promise<boolean>;
  /** Swaps a pinned item with its neighbour. */
  move: (ulid: string, by: -1 | 1) => Promise<boolean>;
  reload: () => void;
}

const FAILURES: Record<PinAction, string> = {
  pin: 'Couldn’t pin. Try again.',
  unpin: 'Couldn’t unpin. Try again.',
  reorder: 'Couldn’t change the order. Try again.',
};

/**
 * The pins of the Event being browsed. Changes are optimistic: they show at
 * once, and return to how they were when the server refuses them. The server
 * decides who may pin; this page only hides the controls from everyone else.
 */
export function usePins(eventUlid: string, enabled: boolean, revision: number): EventPins {
  const [loaded, setLoaded] = useState<LoadedPins | null>(null);
  // What this page last did to items of Events whose pins it has not loaded.
  const [changed, setChanged] = useState<ReadonlyMap<string, boolean>>(() => new Map());
  const [failed, setFailed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const running = useRef(false);
  // Counts changes, so a listing requested before one cannot undo it.
  const changes = useRef(0);
  const current = loaded?.event === eventUlid ? loaded : null;
  const reload = useCallback(() => setAttempt((value) => value + 1), []);

  useEffect(() => { setChanged(new Map()); }, [revision]);
  useEffect(() => {
    setFailed(false);
    if (!eventUlid || !enabled) return;
    let active = true;
    const before = changes.current;
    void Promise.resolve()
      .then(() => fetchWrapper.get(`/api/events/${encodeURIComponent(eventUlid)}/pins`) as Promise<PinsResponse>)
      .then(({ data }) => { if (active && before === changes.current) setLoaded({ event: eventUlid, items: data }); })
      .catch(() => { if (active) setFailed(true); });
    return () => { active = false; };
  }, [eventUlid, enabled, revision, attempt]);

  const send = async (event: string, action: PinAction, files: string[], next: EventMediaItem[] | null): Promise<boolean> => {
    if (running.current) return false;
    running.current = true;
    changes.current += 1;
    setBusy(true);
    const previousLoaded = loaded;
    const previousChanged = changed;
    if (next) setLoaded({ event, items: next });
    if (action !== 'reorder') setChanged(new Map([...changed, ...files.map((ulid): [string, boolean] => [ulid, action === 'pin'])]));
    try {
      const { data } = await (fetchWrapper.post(`/api/admin/events/${encodeURIComponent(event)}/pins`, { action, files }) as Promise<PinsResponse>);
      // Someone may have moved to another Event meanwhile; its own pins stay.
      setLoaded((now) => now?.event === event ? { event, items: data } : now);
      return true;
    } catch (error) {
      setLoaded((now) => now?.event === event ? previousLoaded : now);
      setChanged(previousChanged);
      toast.error(typeof error === 'string' ? error : FAILURES[action]);
      return false;
    } finally {
      // Any listing still under way predates this change, or was dropped for it.
      changes.current += 1;
      running.current = false;
      setBusy(false);
      reload();
    }
  };

  return {
    items: current?.items ?? [],
    failed: failed && !current,
    busy,
    reload,
    isPinned: (item) => current && item.event?.ulid === current.event
      ? current.items.some((pin) => pin.ulid === item.ulid)
      : changed.get(item.ulid) ?? !!item.pinned,
    exceeds: (event, adding) => current?.event === event && current.items.length + adding > MAX_PINS,
    setPinned: (event, items, pinned) => {
      const ulids = items.map((item) => item.ulid);
      const pins = current?.event === event ? current.items : null;
      const next = pins && (pinned
        ? [...pins, ...items.filter((item) => !pins.some((pin) => pin.ulid === item.ulid))]
        : pins.filter((pin) => !ulids.includes(pin.ulid)));
      return send(event, pinned ? 'pin' : 'unpin', ulids, next);
    },
    move: (ulid, by) => {
      const from = current?.items.findIndex((pin) => pin.ulid === ulid) ?? -1;
      const moved = current?.items[from];
      const neighbour = current?.items[from + by];
      if (!current || !moved || !neighbour) return Promise.resolve(false);
      const next = [...current.items];
      next[from] = neighbour;
      next[from + by] = moved;
      return send(current.event, 'reorder', next.map((pin) => pin.ulid), next);
    },
  };
}
