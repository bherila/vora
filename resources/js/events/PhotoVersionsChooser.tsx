import { RotateCw } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { eventError, type EventMediaItem } from '@/events/types';
import { MAX_UNGROUP, UngroupPanel, ungroupTileState } from '@/events/UngroupPanel';
import { type PhotoVersion, type PhotoVersionList, type PhotoVersionsState, usePhotoVersions } from '@/events/usePhotoVersions';
import { photoFormat, versionName, VersionThumb } from '@/events/version-parts';
import { VersionPicker } from '@/events/VersionPicker';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { formatBytes } from '@/media/types';

interface PhotoDetailsProps {
  item: EventMediaItem;
}

/** Describe presence only. Original metadata, including coordinates, stays in the file. */
export function PhotoDetails({ item }: PhotoDetailsProps) {
  const details = item.photo_details;
  const metadata = !details?.metadata_known ? t('Metadata not inspected') : [
    details.has_capture_time && t('Capture time'),
    details.has_camera && t('Camera details'),
    details.has_gps && t('Location metadata'),
  ].filter(Boolean).join(' · ') || t('No capture, camera or location metadata detected');

  return <span className="grid gap-1 text-xs text-muted-foreground">
    <span>{photoFormat(item)} · {details?.width && details.height ? `${t(':width × :height pixels', { width: details.width, height: details.height })} · ` : ''}{formatBytes(item.size_bytes)}</span>
    <span>{metadata}</span>
  </span>;
}

/** Slots in the strip: wide screens show up to 4 versions, phones up to 5. Past that, one slot less and +N. */
export const WIDE_STRIP_SLOTS = 4;
export const NARROW_STRIP_SLOTS = 5;

type StripEntry = PhotoVersion | { variant: EventMediaItem; number: null };

/**
 * The strip's thumbnails and how many more the +N button stands for. The
 * strip never grows: past `slots` versions it shows one less and +N. The
 * version on screen takes the last slot when it is not among the first, so
 * its ring stays visible, also when it is not on the first page.
 */
export function stripSlots(entries: PhotoVersion[], total: number, current: EventMediaItem, slots: number): { shown: StripEntry[]; more: number } {
  const count = total <= slots ? total : slots - 1;
  const shown: StripEntry[] = entries.slice(0, count);
  if (count > 0 && !shown.some(({ variant }) => variant.ulid === current.ulid)) {
    const entry = entries.find(({ variant }) => variant.ulid === current.ulid) ?? { variant: current, number: null };
    if (shown.length >= count) shown[count - 1] = entry;
    else shown.push(entry);
  }
  return { shown, more: Math.max(0, total - count) };
}

interface VersionStripProps {
  item: EventMediaItem;
  versions: PhotoVersionsState;
  slots: number;
  disabled: boolean;
  onChoose: (ulid: string) => void;
  onMore: () => void;
}

function VersionStrip({ item, versions, slots, disabled, onChoose, onMore }: VersionStripProps) {
  const { list, error } = versions;
  if (error) return <section aria-label={t('Photo versions')} className="flex min-w-0 items-center gap-1 text-xs text-destructive">
    <span role="alert" className="truncate" title={error}>{t('Versions didn’t load')}</span>
    <Button type="button" variant="ghost" size="icon-sm" aria-label={t('Try versions again')} title={error} disabled={disabled} onClick={versions.reload}><RotateCw aria-hidden="true" /></Button>
  </section>;
  if (!list) {
    const expected = Math.min(item.photo_versions?.visible_count ?? 2, slots);
    return <section aria-label={t('Photo versions')} className="flex shrink-0 items-center gap-1.5 p-1">
      <span role="status" className="sr-only">{t('Loading versions…')}</span>
      {Array.from({ length: expected }, (_, index) => <span key={index} aria-hidden="true" className="size-10 animate-pulse rounded bg-muted" />)}
    </section>;
  }
  if (list.total < 2 || !list.entries.length) return null;
  const { shown, more } = stripSlots(list.entries, list.total, item, slots);

  return <section aria-label={t('Photo versions')} className="min-w-0 shrink-0">
    <ul className="flex flex-nowrap items-center gap-1.5 p-1">
      {shown.map((entry) => {
        const current = entry.variant.ulid === item.ulid;
        const show = entry.number === null ? t('Show this version')
          : entry.variant.ulid === list.preferredUlid ? t('Show the preferred version') : t('Show version :number', { number: entry.number });
        const label = `${show} · ${photoFormat(entry.variant)} · ${entry.variant.uploader.display_name}`;
        return <li key={entry.variant.ulid} className="shrink-0">
          <button
            type="button"
            className={cn(
              'relative block size-10 overflow-hidden rounded bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
              current ? 'ring-2 ring-primary ring-offset-2 ring-offset-background' : 'cursor-pointer opacity-80 hover:opacity-100 hover:ring-2 hover:ring-ring disabled:opacity-50',
            )}
            aria-label={label}
            title={label.replace(/^Show /, '')}
            aria-current={current ? 'true' : undefined}
            disabled={disabled || current}
            onClick={() => onChoose(entry.variant.ulid)}
          >
            <VersionThumb variant={entry.variant} fit="cover" className="h-10 w-10" />
          </button>
        </li>;
      })}
      {more > 0 && <li className="shrink-0">
        <button
          type="button"
          className="grid size-10 cursor-pointer place-items-center rounded border bg-muted text-xs font-semibold hover:ring-2 hover:ring-ring focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring disabled:opacity-50"
          aria-label={tc('Choose from all :count versions', list.total)}
          title={tc('Choose from all :count versions', list.total)}
          aria-haspopup="dialog"
          disabled={disabled}
          onClick={onMore}
        >+{more}</button>
      </li>}
    </ul>
  </section>;
}

interface UngroupMode {
  marked: string[];
  /** The version on the stage: the one tapped last. */
  stage: EventMediaItem;
}

interface EventPhotoVersionsOptions {
  previousStrip?: PhotoVersionList | null;
  onWarmPhoto?: ((ulid: string) => void) | undefined;
  item: EventMediaItem;
  /** The photo is in a group the viewer can see, and may switch versions. */
  enabled: boolean;
  wide: boolean;
  disabled: boolean;
  onChoose: (ulid: string) => void;
  /** Which versions this viewer may take out: their own, or any for an Event admin. */
  canSeparate?: ((version: EventMediaItem) => boolean) | undefined;
  /** After an Ungroup commits, with the versions it took out. Without it there is no Ungroup. */
  onSeparated?: ((ulids: string[]) => void) | undefined;
}

export interface EventPhotoVersions {
  list: PhotoVersionList | null;
  /** For the top bar (wide) or the left of the phone's Photo actions row; includes the version picker. */
  strip: ReactNode;
  /** "6 versions · Version 2" with Ungroup…, under the file line. */
  versionLine: ReactNode;
  /** The Ungroup panel while ungrouping, in place of the sidebar or the phone details. */
  panel: ReactNode;
  /** While ungrouping, everything else is hidden or inert. */
  ungrouping: boolean;
  /** What the stage shows: the item, or while ungrouping the version tapped last. */
  stageItem: EventMediaItem;
  /** Leave Ungroup without changing anything (Esc, or Cancel). */
  cancelUngroup: () => void;
}

const ORGANIZE = '/api/events/media/organize';

/**
 * Versions in the Event viewer: the strip, the version picker behind +N, the
 * version line and Ungroup. One request feeds them all.
 */
export function useEventPhotoVersions({ item, previousStrip, onWarmPhoto, enabled, wide, disabled, onChoose, canSeparate, onSeparated }: EventPhotoVersionsOptions): EventPhotoVersions {
  const versions = usePhotoVersions(item.ulid, enabled);
  const [picking, setPicking] = useState(false);
  const [mode, setMode] = useState<UngroupMode | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const { list } = versions;
  const active = enabled && !!list && list.total > 1 && list.entries.length > 0;
  const separable = (version: EventMediaItem): boolean => !!canSeparate?.(version);
  const preferredUlid = list?.preferredUlid ?? '';
  const canUngroup = active && !!canSeparate && !!onSeparated
    && list.entries.some((entry) => entry.variant.ulid !== preferredUlid && separable(entry.variant));
  const ungrouping = active && mode !== null;

  const startUngroup = (): void => {
    setPicking(false);
    setError('');
    setMode({ marked: [], stage: item });
  };
  const cancelUngroup = (): void => {
    if (busy) return;
    setMode(null);
    setError('');
  };
  const tap = (entry: PhotoVersion): void => {
    if (!mode || busy || !list) return;
    const state = ungroupTileState(entry, preferredUlid, mode.marked, list.total, separable);
    const ulid = entry.variant.ulid;
    const marked = state === 'taking-out' ? mode.marked.filter((value) => value !== ulid)
      : state === 'stays' && mode.marked.length < MAX_UNGROUP ? [...mode.marked, ulid] : mode.marked;
    setMode({ marked, stage: entry.variant });
  };
  const commit = async (): Promise<void> => {
    if (!mode || !mode.marked.length || busy) return;
    const files = mode.marked;
    const body = { action: 'separate', event: item.event?.ulid, files };
    setBusy(true);
    setError('');
    try {
      // The panel is the review: it shows every version and what happens to
      // it, and the button names the count. The preview still checks each
      // file's permission and binds the confirmation to this exact selection,
      // so a change in between is refused rather than applied.
      const { data: preview } = await fetchWrapper.post(ORGANIZE, body) as { data: { count: number; confirmation?: string } };
      if (preview.count !== files.length || !preview.confirmation) throw new Error(t('These versions changed. Check them and try again.'));
      await fetchWrapper.post(ORGANIZE, { ...body, confirmation: preview.confirmation });
      toast.success(tc('Ungrouped 1 version. It is its own photo now.|Ungrouped :count versions. They are their own photos now.', files.length));
      setMode(null);
      versions.reload();
      onSeparated?.(files);
    } catch (reason) {
      setError(eventError(reason));
    } finally {
      setBusy(false);
    }
  };

  const current = list?.entries.find(({ variant }) => variant.ulid === item.ulid) ?? null;
  // Keep the same group's thumbnails in place while rechecking the new
  // version. Picker, Ungroup and other actions only use the fresh response.
  const sameGroup = previousStrip && previousStrip.preferredUlid === item.photo_versions?.preferred_ulid
    && previousStrip.total === item.photo_versions.visible_count && previousStrip.entries.some(({ variant }) => variant.ulid === item.ulid);
  const stripVersions = !list && !versions.error && sameGroup ? { ...versions, list: previousStrip } : versions;
  const strip = enabled && !ungrouping && <VersionStrip item={item} versions={stripVersions} slots={wide ? WIDE_STRIP_SLOTS : NARROW_STRIP_SLOTS} disabled={disabled} onChoose={onChoose} onMore={() => setPicking(true)} />;
  const picker = active && picking && !ungrouping && <VersionPicker
    versions={versions} onWarmPhoto={onWarmPhoto} currentUlid={item.ulid} sheet={!wide}
    onChoose={onChoose} onClose={() => setPicking(false)} onUngroup={canUngroup ? startUngroup : undefined}
  />;
  const versionLine = active && <p className="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground">
    <span>{current ? tc(':count versions · :current', list.total, { current: versionName(current, preferredUlid) }) : tc(':count versions', list.total)}</span>
    {canUngroup && <Button type="button" variant="link" size="sm" className="h-auto p-0 text-xs text-foreground" disabled={disabled} onClick={startUngroup}>{t('Ungroup…')}</Button>}
  </p>;
  const panel = ungrouping && <UngroupPanel
    versions={versions} columns={wide ? 3 : 4} marked={mode.marked} stageUlid={mode.stage.ulid} separable={separable}
    busy={busy} error={error} onTap={tap} onCancel={cancelUngroup} onCommit={() => void commit()}
  />;

  return {
    list,
    strip: <>{strip}{picker}</>,
    versionLine,
    panel,
    ungrouping,
    stageItem: ungrouping ? mode.stage : item,
    cancelUngroup,
  };
}
