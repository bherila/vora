import { ChevronLeft, ChevronRight, Pin, Play } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import type { EventMediaItem } from '@/events/types';
import type { EventPins } from '@/events/usePins';
import { t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { MediaThumbnail } from '@/media/MediaGrid';
import { tileDuration } from '@/media/TileBadges';
import { safeInternalUrl } from '@/security/dom-url';

/** A pinned card is found by its words, so an untitled one says what it is. */
function pinLabel(item: EventMediaItem): string {
  return item.title || (item.type === 'video' ? t('Video by :name', { name: item.uploader.display_name }) : t('Photo by :name', { name: item.uploader.display_name }));
}

interface PinnedMediaProps {
  pins: EventPins;
  /** Admins only: change the order and unpin. */
  canArrange: boolean;
  getHref: (item: EventMediaItem) => string;
}

/** What the organizers pinned, above the days. The items also keep their place in the gallery. */
export function PinnedMedia({ pins, canArrange, getHref }: PinnedMediaProps) {
  const [arranging, setArranging] = useState(false);
  const [announcement, setAnnouncement] = useState('');
  const list = useRef<HTMLUListElement>(null);
  const emptied = useRef<HTMLParagraphElement>(null);
  // The control used last, until its change is settled and drawn.
  const used = useRef<{ ulid: string; control: '-1' | '1' | 'unpin'; index: number; settled: boolean } | null>(null);
  const { items } = pins;
  const editing = canArrange && arranging;

  // Moving or removing a card drops focus from its button, and so does undoing that. Put it
  // back on the card, or on the one that took its place, unless the person has gone elsewhere.
  useEffect(() => {
    const target = used.current;
    if (!target) return;
    if (target.settled) used.current = null;
    const focused = document.activeElement;
    if (focused && focused !== document.body && !(focused instanceof HTMLButtonElement && focused.disabled)) return;
    const buttons = Array.from(list.current?.querySelectorAll<HTMLButtonElement>('button[data-pin-control]') ?? []).filter((button) => !button.disabled);
    const own = buttons.filter((button) => button.dataset.pin === target.ulid);
    const unpins = buttons.filter((button) => button.dataset.pinControl === 'unpin');
    (own.find((button) => button.dataset.pinControl === target.control) ?? own[0] ?? unpins[target.index] ?? unpins.at(-1) ?? emptied.current)?.focus();
  }, [items]);

  const change = (item: EventMediaItem, index: number, control: '-1' | '1' | 'unpin', done: string, send: () => Promise<boolean>): void => {
    const target = { ulid: item.ulid, control, index, settled: false };
    used.current = target;
    void send().then((saved) => {
      target.settled = true;
      if (saved) setAnnouncement(done);
    });
  };
  const move = (item: EventMediaItem, index: number, by: -1 | 1): void =>
    change(item, index, by === 1 ? '1' : '-1', tc(':item is now :index of :count.', items.length, { item: pinLabel(item), index: index + by + 1 }), () => pins.move(item.ulid, by));
  const unpin = (item: EventMediaItem, index: number, event: string): void =>
    change(item, index, 'unpin', t(':item is no longer pinned.', { item: pinLabel(item) }), () => pins.setPinned(event, [item], false));

  if (items.length === 0) {
    if (editing) return <p ref={emptied} tabIndex={-1} className="text-sm text-muted-foreground">{t('Nothing is pinned now.')}</p>;
    return pins.failed
      ? <p className="text-sm text-muted-foreground">{t('Pinned items couldn’t load.')}{' '}<button type="button" className="underline underline-offset-4" onClick={pins.reload}>{t('Try again')}</button></p>
      : null;
  }

  return <section aria-label={t('Pinned')} data-pinned-media className="space-y-1 pb-2">
    <div className="flex min-h-9 items-center justify-between gap-2">
      <h3 className="flex items-center gap-1.5 text-sm font-semibold"><Pin aria-hidden="true" className="size-4" />{t('Pinned')}</h3>
      {canArrange && <Button type="button" variant="ghost" size="sm" aria-pressed={arranging} onClick={() => setArranging(!arranging)}>{arranging ? t('Done') : t('Arrange')}</Button>}
    </div>
    {/* A row to swipe on phones, so the days stay close; a grid from `sm`. */}
    <ul ref={list} className="-mx-4 flex gap-2.5 overflow-x-auto px-4 pb-1 [scrollbar-width:none] sm:mx-0 sm:grid sm:grid-cols-[repeat(auto-fill,minmax(17.5rem,1fr))] sm:gap-x-3 sm:gap-y-4 sm:overflow-visible sm:px-0">
      {items.map((item, index) => {
        const label = pinLabel(item);
        const href = safeInternalUrl(getHref(item));
        const card = <>
          <span className="relative block aspect-video overflow-hidden rounded-md bg-muted">
            <MediaThumbnail item={item} priority />
            {item.type === 'video' && <span aria-hidden="true" className="pointer-events-none absolute inset-0 flex items-center justify-center">
              <span className="flex size-11 items-center justify-center rounded-full bg-black/55 text-white"><Play className="size-5 fill-current" /></span>
            </span>}
            {item.type === 'video' && !!item.video_duration_ms && <span aria-hidden="true" className="pointer-events-none absolute bottom-1.5 right-1.5 rounded bg-black/75 px-1.5 py-0.5 text-xs font-semibold text-white">{tileDuration(item.video_duration_ms)}</span>}
          </span>
          <span className="line-clamp-2 break-words text-sm font-medium text-foreground">{label}</span>
        </>;
        const cardClass = 'grid gap-1.5 rounded-md';
        return <li key={item.ulid} className={cn('grid min-w-0 shrink-0 content-start gap-1.5 sm:w-auto', items.length === 1 ? 'w-full' : 'w-[78%]')}>
          {href ? <a href={href} aria-label={t('Open :label', { label })} className={cn(cardClass, 'focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-ring')}>{card}</a> : <div className={cardClass}>{card}</div>}
          {editing && <div role="group" aria-label={t('Arrange :label', { label })} className="flex gap-1.5">
            <Button type="button" variant="outline" size="icon" data-pin={item.ulid} data-pin-control="-1" aria-label={t('Move :label earlier', { label })} title={t('Move earlier')} disabled={index === 0} onClick={() => move(item, index, -1)}><ChevronLeft aria-hidden="true" /></Button>
            <Button type="button" variant="outline" size="icon" data-pin={item.ulid} data-pin-control="1" aria-label={t('Move :label later', { label })} title={t('Move later')} disabled={index === items.length - 1} onClick={() => move(item, index, 1)}><ChevronRight aria-hidden="true" /></Button>
            <Button type="button" variant="outline" data-pin={item.ulid} data-pin-control="unpin" aria-label={t('Unpin :label', { label })} onClick={() => { if (item.event) unpin(item, index, item.event.ulid); }}>{t('Unpin')}</Button>
          </div>}
        </li>;
      })}
    </ul>
    <p role="status" className="sr-only">{announcement}</p>
  </section>;
}

export interface PinToggle {
  pinned: boolean;
  /** The Event already has as many pins as it can. */
  full: boolean;
  eventName: string;
  toggle: () => void;
}

/** The viewer's pin control. Rendered for admins only. */
export function PinButton({ pinned, full, eventName, toggle }: PinToggle) {
  const blocked = full && !pinned;
  return <div className="grid gap-1.5">
    <Button type="button" variant={pinned ? 'default' : 'outline'} aria-pressed={pinned} disabled={blocked} onClick={toggle}>
      <Pin aria-hidden="true" className={cn(pinned && 'fill-current')} />{pinned ? t('Pinned') : t('Pin to top')}
    </Button>
    <p className="text-xs text-muted-foreground">
      {blocked ? t('This event has 6 pins. Unpin one first.')
        : pinned ? t('Shows first in :event_name for everyone who can see it. Select again to unpin.', { event_name: eventName })
          : t('Shows it first in :event_name, above the days.', { event_name: eventName })}
    </p>
  </div>;
}
