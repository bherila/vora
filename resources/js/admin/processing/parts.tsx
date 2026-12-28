import { type IconName, IconTile, type Tone } from 'bwh-ui';
import { ImageOff, VideoOff } from 'lucide-react';
import type { ReactNode } from 'react';

import { ProtectedImage } from '@/components/protected-image';
import { formatNumber, t } from '@/lib/i18n';

import type { Uploaded } from './types';

interface StripProps {
  tone: Tone;
  icon: IconName;
  title: string;
  children: ReactNode;
  /** Numbers or buttons at its end. */
  end?: ReactNode;
  /** Announced when it appears: something is wrong. */
  alert?: boolean;
}

/** One line about how things are, with its icon. */
export function Strip({ tone, icon, title, children, end, alert = false }: StripProps) {
  return (
    <div role={alert ? 'alert' : undefined} className={`flex flex-wrap items-center justify-between gap-x-8 gap-y-4 rounded-xl px-4 py-4 ${tone === 'alert' ? 'bg-ui-alert-tint' : 'bg-ui-panel'}`}>
      <div className="flex min-w-0 flex-1 basis-64 items-start gap-3.5">
        <IconTile name={icon} tone={tone} />
        <div className="min-w-0 space-y-0.5">
          <p className="font-semibold text-ui-fg">{title}</p>
          <p className={`max-w-[65ch] text-sm ${tone === 'alert' ? 'text-ui-fg' : 'text-ui-fg-muted'}`}>{children}</p>
        </div>
      </div>
      {end}
    </div>
  );
}

interface NumbersProps {
  items: readonly { label: string; value: number }[];
}

export function Numbers({ items }: NumbersProps) {
  return (
    <dl className="flex w-full justify-between gap-8 sm:w-auto">
      {items.map(({ label, value }) => (
        <div key={label} className="flex flex-col-reverse">
          <dt className="text-xs text-ui-fg-muted">{label}</dt>
          <dd className="text-xl font-bold tabular-nums">{formatNumber(value)}</dd>
        </div>
      ))}
    </dl>
  );
}

interface QueueSectionProps {
  /** Names the heading, for the list below it. */
  id: string;
  title: string;
  count?: number;
  note?: string;
  action?: ReactNode;
  children: ReactNode;
}

export function QueueSection({ id, title, count, note, action, children }: QueueSectionProps) {
  return (
    <section aria-labelledby={id} className="space-y-2.5">
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <div className="flex flex-wrap items-baseline gap-x-2.5">
          <h2 id={id} className="ui-heading">
            {title}
            {count !== undefined && <span className="ml-1.5 font-medium text-ui-fg-muted tabular-nums">{formatNumber(count)}</span>}
          </h2>
          {note !== undefined && <p className="text-sm text-ui-fg-muted">{note}</p>}
        </div>
        {action}
      </div>
      {children}
    </section>
  );
}

interface QueueRowsProps {
  labelledBy: string;
  /** Over the columns where there is room for them; each cell also reads by itself. */
  columns: readonly string[];
  /** The columns' widths, as a `md:grid-cols-[…]` class. The rows use the same one. */
  grid: string;
  children: ReactNode;
}

export function QueueRows({ labelledBy, columns, grid, children }: QueueRowsProps) {
  return (
    <div className="overflow-hidden rounded-xl bg-ui-panel text-sm text-ui-fg">
      <div aria-hidden="true" className={`hidden gap-x-6 px-4 py-2 text-xs font-medium text-ui-fg-muted md:grid ${grid}`}>
        {columns.map((column, index) => <span key={index} className={column === '' || index < 2 ? undefined : 'md:text-right'}>{column}</span>)}
      </div>
      <ul role="list" aria-labelledby={labelledBy} className="divide-y divide-ui-line md:border-t md:border-ui-line">{children}</ul>
    </div>
  );
}

interface QueueRowProps {
  grid: string;
  children: ReactNode;
}

export function QueueRow({ grid, children }: QueueRowProps) {
  return <li className={`grid items-start text-ui-fg gap-x-6 gap-y-2.5 px-4 py-3 ${grid}`}>{children}</li>;
}

interface FiguresProps {
  items: readonly { label: string; value: string }[];
}

/** The last columns. On a phone they are one line, and each says what it is; elsewhere the column's heading does. */
export function Figures({ items }: FiguresProps) {
  return (
    <div className="flex flex-wrap gap-x-4 gap-y-1 tabular-nums md:contents">
      {items.map(({ label, value }) => (
        <span key={label} className="md:text-right"><span className="text-ui-fg-muted md:sr-only">{label}</span> {value}</span>
      ))}
    </div>
  );
}

interface UploadedNameProps {
  item: Uploaded;
  kind: 'video' | 'clip' | 'photo';
}

/** The picture, the name and who uploaded it. */
export function UploadedName({ item, kind }: UploadedNameProps) {
  const Placeholder = kind === 'photo' ? ImageOff : VideoOff;
  const name = item.name ?? (kind === 'photo' ? t('Photo in a private chat') : t('Video in a private chat'));
  const from = [item.uploader, item.event].filter((part): part is string => part !== null && part !== '');

  return (
    <div className="flex min-w-0 items-start gap-3">
      {item.thumbnail_url !== null
        ? <ProtectedImage src={item.thumbnail_url} alt="" loading="lazy" className="h-11 w-16 shrink-0 rounded-md object-cover" />
        : <span aria-hidden="true" className="flex h-11 w-16 shrink-0 items-center justify-center rounded-md bg-ui-panel-hover text-ui-fg-muted"><Placeholder className="size-4.5" /></span>}
      <div className="min-w-0">
        {item.url === null
          ? <span className="block text-[0.9375rem] font-semibold">{name}</span>
          : <a href={item.url} className="block text-[0.9375rem] font-semibold text-ui-fg wrap-anywhere hover:underline">{name}</a>}
        {kind === 'clip' && <span className="block text-ui-fg-muted">{t('Clip of a Live Photo')}</span>}
        {from.length > 0 && <span className="block text-ui-fg-muted wrap-anywhere">{from.join(' · ')}</span>}
      </div>
    </div>
  );
}

interface AllDoneProps {
  title: string;
  children: ReactNode;
}

export function AllDone({ title, children }: AllDoneProps) {
  return (
    <div className="flex flex-col items-center gap-3 rounded-xl bg-ui-panel px-6 py-10 text-center">
      <IconTile name="circle-check" tone="ok" />
      <h2 className="ui-heading">{title}</h2>
      <p className="text-sm text-ui-fg-muted">{children}</p>
    </div>
  );
}
