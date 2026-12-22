import { Eye, EyeOff } from 'lucide-react';
import { type ExternalToast, toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { fetchWrapper } from '@/fetchWrapper';
import type { ViewerHidden } from '@/media/types';

export const HIDDEN_ITEMS_PATH = '/me/hidden';

/** One version of a grouped photo, or the photo with every version. */
export type HideScope = 'version' | 'photo';

export interface HideResult extends ViewerHidden {
  /** The version to show next, when others of the photo are still in view. */
  next_ulid: string | null;
}

export function hideError(error: unknown): string {
  return error instanceof Error ? error.message : typeof error === 'string' ? error : 'The request could not be completed.';
}

/** Hides an item from this viewer only. */
export async function hideMedia(ulid: string, scope: HideScope): Promise<HideResult> {
  return ((await fetchWrapper.post('/api/hidden-items', { media: ulid, scope })) as { data: HideResult }).data;
}

/** Undoes one Hide. Returns another hide that still covers the item, if there is one. */
export async function unhideMedia(hide: string): Promise<ViewerHidden | null> {
  const response = await fetchWrapper.delete(`/api/hidden-items/${encodeURIComponent(hide)}`) as { data?: { still_hidden?: ViewerHidden | null } } | null;
  return response?.data?.still_hidden ?? null;
}

/** Says that the item is back, or why it stays hidden. */
export function unhiddenToast(back: string, still: ViewerHidden | null, options?: ExternalToast): void {
  if (still) toast.info(`Still hidden: you also hid ${still.whole_photo ? 'the whole photo' : 'this version on its own'}.`, options);
  else toast.success(back, options);
}

/** The most items one selection hides (HideSelectionRequest). */
export const HIDE_SELECTION_LIMIT = 100;

export interface HideSelectionResult {
  /** One hide per photo or video, for Undo. */
  hides: string[];
  /** How many of the items sent are hidden now. */
  hidden: number;
}

/** Hides several photos and videos from this viewer only, each with all its versions. */
export async function hideSelection(ulids: string[]): Promise<HideSelectionResult> {
  return ((await fetchWrapper.post('/api/hidden-items/bulk', { ulids })) as { data: HideSelectionResult }).data;
}

/** Brings back everything one selection hid. */
export async function unhideSelection(hides: string[]): Promise<void> {
  await fetchWrapper.delete('/api/hidden-items/bulk', { hides });
}

/** Longer than a plain notice: it holds the quickest way back. */
const UNDO_MS = 10_000;

/** Says what was hidden, with Undo and the way to the list that keeps it. */
export function hiddenToast(message: string, onUndo: () => Promise<void>, description?: string): void {
  toast.success(message, {
    ...(description ? { description } : {}),
    duration: UNDO_MS,
    closeButton: true,
    action: { label: 'Undo', onClick: () => { onUndo().catch((error: unknown) => toast.error(hideError(error))); } },
    cancel: { label: 'Hidden items', onClick: () => { window.location.assign(HIDDEN_ITEMS_PATH); } },
  });
}

export function hiddenMessage(type: string, scope: HideScope, versionsLeft = 0): string {
  if (scope === 'version' && versionsLeft > 0) {
    return versionsLeft === 1 ? 'Version hidden. The other one stays.' : `Version hidden. The other ${versionsLeft} stay.`;
  }
  return `${type === 'video' ? 'Video' : 'Photo'} hidden from your view.`;
}

interface SelectedForHide {
  type: string;
  photo_versions?: { visible_count: number } | null;
}

/** What a hidden selection's toast says, and what it adds about versions and items that stay. */
export function hiddenSelectionMessage(sent: SelectedForHide[], hidden: number, own: number): { message: string; description: string } {
  const kind = sent.every(({ type }) => type === 'photo') ? 'photo' : sent.every(({ type }) => type === 'video') ? 'video' : 'item';
  const missed = sent.length - hidden;
  return {
    message: `${hidden} ${kind}${hidden === 1 ? '' : 's'} hidden from your view.`,
    description: [
      sent.some((item) => (item.photo_versions?.visible_count ?? 1) > 1) && 'Photos with versions are hidden with all of them.',
      own > 0 && (own === 1 ? 'Your own upload stays.' : `Your own ${own} uploads stay.`),
      missed > 0 && `${missed} could not be hidden.`,
    ].filter(Boolean).join(' '),
  };
}

interface HideSelectedActionProps {
  /** Selected items the viewer can hide. */
  count: number;
  /** Selected items the viewer uploaded, which stay. */
  own: number;
  busy: boolean;
  onHide: () => void;
}

/** Hide in a gallery's Select mode. Like Hide in the viewer, it is not offered for the viewer's own uploads. */
export function HideSelectedAction({ count, own, busy, onHide }: HideSelectedActionProps) {
  if (count === 0) return null;
  const tooMany = count > HIDE_SELECTION_LIMIT;
  return <>
    <Button type="button" size="sm" variant="outline" disabled={busy || tooMany} onClick={onHide}><span>Hide<span className="max-sm:sr-only"> selected</span>{own > 0 && ` (${count})`}</span></Button>
    {own > 0 && <span className="text-xs text-muted-foreground">Your own uploads stay.</span>}
    {tooMany && <span className="text-xs text-muted-foreground">Hide up to {HIDE_SELECTION_LIMIT} items at a time.</span>}
  </>;
}

interface HideActionProps {
  /** Versions of the photo in this viewer's view; 1 hides at once, more asks which. */
  versions: number;
  uploader: string;
  disabled?: boolean;
  onHide: (scope: HideScope) => void;
}

/** Hide, next to Report. A photo with versions offers this one or all of them. */
export function HideAction({ versions, uploader, disabled = false, onHide }: HideActionProps) {
  if (versions < 2) {
    return <Button type="button" variant="ghost" size="sm" disabled={disabled} onClick={() => onHide('photo')}><EyeOff aria-hidden="true" />Hide</Button>;
  }
  const others = versions - 1;
  return <DropdownMenu>
    <DropdownMenuTrigger asChild>
      <Button type="button" variant="ghost" size="sm" disabled={disabled}><EyeOff aria-hidden="true" />Hide…</Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent align="start" side="top" className="w-72">
      <DropdownMenuItem onClick={() => onHide('version')}>
        <span className="grid gap-0.5"><span>Hide this version</span><span className="text-xs text-muted-foreground">{others === 1 ? 'The other one stays.' : `The other ${others} stay.`}</span></span>
      </DropdownMenuItem>
      <DropdownMenuItem onClick={() => onHide('photo')}>
        <span className="grid gap-0.5"><span>{versions === 2 ? 'Hide both versions' : `Hide all ${versions} versions`}</span><span className="text-xs text-muted-foreground">The whole photo leaves your galleries.</span></span>
      </DropdownMenuItem>
      <p className="border-t px-2 py-1.5 text-xs text-muted-foreground">Only you stop seeing it. {uploader} isn’t told. You can undo this in Hidden items.</p>
    </DropdownMenuContent>
  </DropdownMenu>;
}

interface HiddenCoverProps {
  type: string;
  hide: ViewerHidden;
  /** The Event others still see it in. */
  eventName?: string | undefined;
  disabled?: boolean;
  onUnhide: () => void;
  onShowOnce: () => void;
  /** For one hidden version: open the photo without it. */
  onOtherVersions?: (() => void) | undefined;
}

/** Stands in for an item the viewer hid, when a link leads to it. */
export function HiddenCover({ type, hide, eventName, disabled = false, onUnhide, onShowOnce, onOtherVersions }: HiddenCoverProps) {
  const what = type === 'video' ? 'video' : hide.whole_photo ? 'photo' : 'version';
  return <section aria-labelledby="hidden-cover-title" data-test="hidden-cover" className="flex min-h-64 flex-1 flex-col items-center justify-center gap-3 rounded-md bg-muted p-6 text-center">
    <EyeOff aria-hidden="true" className="size-8 text-muted-foreground" />
    <h2 id="hidden-cover-title" className="text-lg font-semibold">You hid this {what}</h2>
    <p className="max-w-sm text-sm text-muted-foreground">Hidden only for you. {eventName ? `Others in ${eventName}` : 'Others'} can still see it.</p>
    <div className="flex flex-wrap justify-center gap-2">
      <Button type="button" disabled={disabled} onClick={onUnhide}><Eye aria-hidden="true" />Unhide</Button>
      <Button type="button" variant="outline" disabled={disabled} onClick={onShowOnce}>Show once</Button>
      {onOtherVersions && <Button type="button" variant="outline" disabled={disabled} onClick={onOtherVersions}>See the other versions</Button>}
    </div>
  </section>;
}
