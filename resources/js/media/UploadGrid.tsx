import { ChevronLeft, CircleHelp, Eye, Grid2x2Plus, Plus, Upload } from 'lucide-react';
import { type DragEvent, type MouseEvent, useCallback, useEffect, useId, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { toast } from 'sonner';

import { AudienceField } from '@/community/AudienceField';
import { InterestPicker } from '@/components/interest-picker';
import { RestrictionNotice } from '@/components/restriction-notice';
import { AlertDialog, AlertDialogContent, AlertDialogDescription, AlertDialogTitle } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { openPage } from '@/events/links';
import { useActiveIdentityId } from '@/identity';
import type { LibraryTerms } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { useOnline } from '@/lib/useOnline';
import { cn } from '@/lib/utils';
import { audienceReaders, profileSharingText } from '@/media/audienceText';
import { DiscardUnsubmittedButton } from '@/media/DiscardUnsubmittedButton';
import { droppedFolders, type FolderSelection, pickedFolder } from '@/media/folderSelection';
import { closeLocalBatch } from '@/media/localUploadQueue';
import { type Audience, formatBytes } from '@/media/types';
import { readUploadDebug } from '@/media/uploadDebug';
import { UploadDebugReadout } from '@/media/UploadDebugReadout';
import { type MediaUploadDestination, type ProfileUploadContext, type UploadCollectionOption, type UploadEventOption } from '@/media/uploadDestination';
import { UploadDestinationPicker } from '@/media/UploadDestinationPicker';
import { destinationUnavailable, fetchBatchMedia, pageDestination, pageOwnerId, serverDestination, submitUploads, type UnsubmittedBatch } from '@/media/uploadGridApi';
import { UploadGridTile } from '@/media/UploadGridTile';
import { UploadIdentityChips } from '@/media/UploadIdentityChips';
import { canContinueEmptyBatch, findRecovery, forgetUpload, type LocalRecovery, type Recovery, rememberUpload } from '@/media/uploadRecovery';
import { UploadReminderOptIn } from '@/media/UploadReminderOptIn';
import { uploadsSkipReview } from '@/media/uploadReview';
import { UploadWakeStatus } from '@/media/UploadWakeStatus';
import { useCompactLayout } from '@/media/useCompactLayout';
import { useEventDraftCheck } from '@/media/useEventDraftCheck';
import { useScreenWakeLock } from '@/media/useScreenWakeLock';
import { useUploadEstimate } from '@/media/useUploadEstimate';
import { type GridTile, isBusy, submittableUlids, useUploadGrid } from '@/media/useUploadGrid';
import { useUploadReminder } from '@/media/useUploadReminder';
import { WindowedTileList } from '@/media/WindowedTileList';
import { activeRestriction } from '@/restrictions';

const ACCEPT = 'image/*,video/*,.heic,.heif';

const AUDIENCE_LABELS: Record<Exclude<Audience, 'specific'>, string> = { everyone: t('Everyone'), followers: t('Followers'), mutuals: t('Mutuals') };

function audienceLabel(audience: Audience, picked: number): string {
  return audience === 'specific' ? (picked === 0 ? t('Only me') : t('Specific people')) : AUDIENCE_LABELS[audience];
}

/** Where a skipped file's copy already is, and why it was skipped. */
function skipReason(tile: GridTile, place: string, yourLibrary: string): { title: string; text: string; href: string | null } {
  const video = tile.type === 'video';
  const kept = t('This upload stays private in Your media.');
  if (tile.skip?.kind === 'in_event') return {
    title: t('Already in :place', { place }),
    text: `${video ? t('You already added this video to this event. It won’t be added again.') : t('You already added this photo to this event. It won’t be added again.')}${tile.media ? ` ${kept}` : ''}`,
    href: null,
  };
  if (tile.skip?.kind === 'outside_window') return {
    title: t('Taken outside :place', { place }),
    text: `${tile.skip.message} ${t('It won’t be added.')}${tile.media ? ` ${kept}` : ''}`,
    href: null,
  };
  if (tile.skip?.kind === 'unsupported') {
    return {
      title: t('Not a photo or video'),
      text: /\.aae$/i.test(tile.name) ? t('This is an edit file from Photos. Only photos and videos are uploaded.') : t('Only photos and videos are uploaded.'),
      href: null,
    };
  }
  if (tile.skip?.kind === 'repeat') return { title: t('Already in this upload'), text: video ? t('You added this video twice, so it is uploaded once.') : t('You added this photo twice, so it is uploaded once.'), href: null };
  const match = tile.skip?.kind === 'duplicate' ? tile.skip.match : null;
  const where = match?.where;
  const title = where === 'not_submitted' ? t('Already uploaded, not submitted')
    : where === 'event' ? t('Already in an event')
      : where === 'library' ? t('Already in :your_library', { your_library: yourLibrary })
        : where === 'persona' ? t('Already on one of your personas')
          : where === 'profile' ? t('Already on your profile') : t('Already in :place', { place });
  const text = where === 'not_submitted'
    ? `${video ? t('You uploaded this video before and haven’t submitted it.') : t('You uploaded this photo before and haven’t submitted it.')} ${match?.reusable ? t('It is included when you submit, instead of uploading it twice.') : t('Submit or delete it from Your media first.')}`
    : `${video ? t('You added this video before, so it is skipped instead of added twice.') : t('You added this photo before, so it is skipped instead of added twice.')}${match?.reusable ? ` ${t('It is still included when you submit.')}` : ''}`;
  const href = !match ? null
    : where === 'event' ? `/events?item=${encodeURIComponent(match.ulid)}`
      : where === 'library' ? (match.library_item_ulid ? `/library/items/${encodeURIComponent(match.library_item_ulid)}` : '/library')
        : `/m/${encodeURIComponent(match.ulid)}`;
  return { title, text, href };
}

interface LocalCopiesNoteProps {
  stored: number;
  bytes: number;
  /** Some unfinished files are not kept here. */
  rest: boolean;
  disabled: boolean;
  onClear: () => void;
  /** This browser may continue a few of them in the background (#508). */
  background: boolean;
  /** Files finished in the background while this page was open. */
  finishedInBackground: number;
  className?: string;
}

/** What this device keeps for recovery, honestly, and a way to clear it. */
function LocalCopiesNote({ stored, bytes, rest, disabled, onClear, background, finishedInBackground, className }: LocalCopiesNoteProps) {
  return <p className={cn('text-[13px]', className)}>
    {tc(':count file saved for recovery on this device.|:count files saved for recovery on this device.', stored)}{rest ? ` ${t('Keep Vora open for the rest.')}` : ''}{' '}
    {background && <>{t('This browser may finish a few small uploads in the background, and may use mobile data. A locked phone may pause them.')}{' '}</>}
    {finishedInBackground > 0 && <>{tc(':count file finished in the background.|:count files finished in the background.', finishedInBackground)}{' '}</>}
    <span className="text-muted-foreground">{t('Using :bytes here.', { bytes: formatBytes(bytes) })}</span>{' '}
    <button type="button" className="underline underline-offset-[3px]" disabled={disabled} onClick={onClear}>{t('Clear local copies')}</button>
  </p>;
}

interface ConfirmState {
  kind: 'leave' | 'stop' | 'clear';
  href?: string;
}

interface UploadGridProps {
  destination: MediaUploadDestination;
  onDestinationChange: (destination: MediaUploadDestination) => void;
  /** Null where the profile is not a destination. */
  profile: ProfileUploadContext | null;
  events: UploadEventOption[] | null;
  eventUploadsRequireReview: boolean;
  collections: UploadCollectionOption[] | null;
  /** What this site calls the Library: libraryTerms(). */
  library: LibraryTerms;
  heading: string;
  back: { href: string; label: string };
  /** Files shared to the app from another app; added once. */
  sharedFiles?: File[] | undefined;
}

/**
 * The /upload page: one square grid of files that check for duplicates and
 * upload as soon as they are added, privately, into one batch. The right
 * column (a bottom bar on a phone) shows progress, who will see the files,
 * and Submit, which shares the batch. Until then only the owner sees them.
 */
export function UploadGrid({
  destination, onDestinationChange, profile, events, eventUploadsRequireReview, collections, library, heading, back, sharedFiles,
}: UploadGridProps) {
  const compact = useCompactLayout();
  const online = useOnline();
  const restriction = activeRestriction('media.upload');
  const activeIdentityId = useActiveIdentityId();
  const characters = profile?.characters ?? [];
  const isProfile = destination.kind === 'profile';
  const characterId = isProfile ? activeIdentityId : null;
  const selectedEvent = destination.kind === 'event' ? events?.find((option) => option.ulid === destination.ulid) : undefined;
  const selectedCollection = destination.kind === 'collection' ? collections?.find((option) => option.ulid === destination.ulid) : undefined;
  const chosen = destination.kind === 'event' ? selectedEvent !== undefined : destination.kind === 'collection' ? selectedCollection !== undefined : true;
  const target = chosen ? serverDestination(destination) : null;
  const grid = useUploadGrid({ destination: target, characterId });
  // The opt-in #510 measurement readout: a local flag on this browser, the signed-in owner only.
  const [debugMode] = useState(() => (pageOwnerId() === null ? null : readUploadDebug()));
  const { remove, retry } = grid;

  const [audience, setAudience] = useState<Audience>('everyone');
  const [audienceUserIds, setAudienceUserIds] = useState<number[]>([]);
  const [discoverable, setDiscoverable] = useState(true);
  const [announce, setAnnounce] = useState(true);
  const [interestIds, setInterestIds] = useState<number[]>(profile?.last_interest_ids ?? []);
  const [tipsOpen, setTipsOpen] = useState(false);
  const [privacyOpen, setPrivacyOpen] = useState(false);
  const [reasonFor, setReasonFor] = useState<number | null>(null);
  const [confirm, setConfirm] = useState<ConfirmState | null>(null);
  const [working, setWorking] = useState(false);
  const [submitCount, setSubmitCount] = useState<number | null>(null);
  const submitting = submitCount !== null;
  const [submitWarning, setSubmitWarning] = useState('');
  const requestIds = useRef(new Map<string, string>());
  const leaving = useRef(false);
  const scanGeneration = useRef(0);
  const [submitted, setSubmitted] = useState<{ count: number; skipped: number } | null>(null);
  const [selecting, setSelecting] = useState(false);
  const [selected, setSelected] = useState<number[]>([]);
  const [dragOver, setDragOver] = useState(false);
  const [scanning, setScanning] = useState(false);
  const [folderNotice, setFolderNotice] = useState('');
  const [recovery, setRecovery] = useState<Recovery | null>(null);
  const [restoreFailed, setRestoreFailed] = useState(false);
  const [resumed, setResumed] = useState<{ batch: string; submitted: number; selected: number; reselectNames: string[] } | null>(null);
  const offer = recovery?.batch;
  const restored = resumed?.batch === grid.batch ? resumed : null;
  const filesRef = useRef<HTMLInputElement>(null);
  const folderRef = useRef<HTMLInputElement>(null);
  const acceptedShare = useRef<File[] | undefined>(undefined);
  const reasonId = useId();
  const skipReview = uploadsSkipReview();

  const busy = grid.tiles.some(isBusy) || grid.pairing || scanning;
  // A suspension leaves stale samples: start the estimate again once recovery settles.
  const estimate = useUploadEstimate(grid.tiles, online && grid.reconciling === 'idle');
  // Opt-in push if a transfer stops while the page is away (#509).
  const reminder = useUploadReminder({ batch: grid.batch, tiles: grid.tiles, notice: grid.notice, finished: submitted !== null });
  const eventCheck = useEventDraftCheck(grid.tiles, selectedEvent?.ulid, busy);
  const tiles = eventCheck.display;
  const inEvent = tiles.filter((tile) => tile.skip?.kind === 'in_event');
  const outsideWindow = tiles.filter((tile) => tile.skip?.kind === 'outside_window');
  const counted = tiles.filter((tile) => tile.status !== 'skipped');
  const uploadedCount = tiles.filter((tile) => tile.status === 'uploaded').length;
  const activeCount = tiles.filter((tile) => tile.status === 'preparing' || tile.status === 'uploading').length;
  const waitingCount = tiles.filter((tile) => tile.status === 'waiting' || tile.status === 'checking').length;
  const failedCount = tiles.filter((tile) => tile.status === 'failed').length;
  const retryable = grid.notice === 'account' ? 0 : tiles.filter((tile) => tile.status === 'failed' && tile.file !== null).length;
  const skippedCount = tiles.length - counted.length;
  const ulids = submittableUlids(tiles);
  const unknown = tiles.filter((tile) => tile.status === 'uploaded' && tile.media && !tile.media.ulid).map((tile) => tile.media!.id);
  const expected = ulids.length + unknown.length + activeCount + waitingCount;
  const hasVideo = tiles.some((tile) => tile.type === 'video' && tile.status !== 'skipped');
  const privateCount = uploadedCount + [...inEvent, ...outsideWindow].filter((tile) => tile.media).length;
  const unsaved = submitted === null && (busy || privateCount > 0);
  const percent = counted.length === 0 ? 0 : (uploadedCount + failedCount + tiles.reduce((sum, tile) => sum + (tile.status === 'preparing' || tile.status === 'uploading' ? tile.progress / 100 : 0), 0)) / counted.length * 100;
  // The system picker may spend minutes fetching iCloud originals before
  // change fires. Keep this separate from busy: no files have arrived yet.
  const [picker, setPicker] = useState<HTMLInputElement | null>(null);
  const holdScreen = picker !== null || busy || submitting;
  const screenWake = useScreenWakeLock(holdScreen);
  useEffect(() => {
    if (!picker) return;
    const finish = (): void => setPicker(null);
    picker.addEventListener('cancel', finish);
    // Some pickers close silently. Bound only the idle screen request, never
    // the selection itself. A later change still starts a normal upload.
    const timeout = window.setTimeout(finish, 10 * 60_000);
    return () => {
      picker.removeEventListener('cancel', finish);
      window.clearTimeout(timeout);
    };
  }, [picker]);

  // Who and where, in words.
  const persona = characterId === null ? undefined : characters.find((character) => character.id === characterId);
  const ownerName = characterId === null ? null : persona?.display_name ?? t('a persona');
  const effectiveAudience = persona?.audience ?? audience;
  const effectiveMembers = persona?.audience_user_ids ?? audienceUserIds;
  const privacyKnown = characterId === null || persona !== undefined;
  const onlyMe = privacyKnown && effectiveAudience === 'specific' && effectiveMembers.length === 0;
  const place = destination.kind === 'event' ? selectedEvent?.name ?? t('an event')
    : destination.kind === 'collection' ? selectedCollection?.name ?? library.name
      : destination.kind === 'library' ? library.yours
        : ownerName === null ? t('your profile') : t(':owner_name\'s profile', { owner_name: ownerName });
  const doneHref = isProfile ? '/me'
    : destination.kind === 'collection' && destination.ulid ? `/library?collection=${encodeURIComponent(destination.ulid)}` : back.href;
  const selectedOnly = selectedEvent?.visibility === 'specific';
  const several = expected !== 1;
  const submitAdds = tc('Submitting adds this to :place.|Submitting adds these to :place.', expected, { place });

  const privacyText = destination.kind === 'event'
    ? selectedEvent
      ? `${eventUploadsRequireReview
        ? selectedOnly ? t('Selected attendees of :name, after review.', { name: selectedEvent.name }) : t('Everyone at :name, after review.', { name: selectedEvent.name })
        : selectedOnly ? t('Selected attendees of :name.', { name: selectedEvent.name }) : t('Everyone at :name.', { name: selectedEvent.name })} ${t('Event access decides this.')}`
      : t('Only you can see these files.')
    : destination.kind === 'collection' && !selectedCollection
      ? t('Choose one of your collections, or “:unfiled”.', { unfiled: library.unfiled })
      : selectedCollection?.shared
        ? skipReview ? t('This collection is shared. Its members can view and save these.') : t('This collection is shared. Its members can view and save these after review.')
        : t('Only you. Share the collection to let others view them.');
  const summary = target === null ? t('Files upload privately. Choose a destination before submitting.') : isProfile
    ? onlyMe
      ? several ? t('Only you can see these uploads. Nothing is posted to the feed.') : t('Only you can see this upload. Nothing is posted to the feed.')
      : [
        profileSharingText({
          readers: privacyKnown ? audienceReaders(effectiveAudience, effectiveMembers.length, ownerName) : t('people allowed by its privacy setting'),
          count: expected, persona: ownerName, skipReview,
        }),
        announce ? several ? t('They are also posted to the feed.') : t('It is also posted to the feed.') : several ? t('They are not posted to the feed.') : t('It is not posted to the feed.'),
        ...(characterId === null ? [discoverable ? several ? t('They are listed in Explore.') : t('It is listed in Explore.') : several ? t('They are not listed in Explore.') : t('It is not listed in Explore.')] : []),
      ].join(' ')
    : destination.kind === 'event'
      ? `${submitAdds} ${eventUploadsRequireReview
        ? selectedOnly ? tc('Selected attendees can see it after review.|Selected attendees can see them after review.', expected) : tc('Everyone at the event can see it after review.|Everyone at the event can see them after review.', expected)
        : selectedOnly ? tc('Selected attendees can see it.|Selected attendees can see them.', expected) : tc('Everyone at the event can see it.|Everyone at the event can see them.', expected)}`
      : selectedCollection?.shared
        ? `${submitAdds} ${skipReview ? tc('Its members can see it.|Its members can see them.', expected) : tc('Its members can see it after review.|Its members can see them after review.', expected)}`
        : `${submitAdds} ${tc('Only you can see it.|Only you can see them.', expected)}`;
  const privacyTitle = target === null ? t('Only you') : destination.kind === 'event' ? (selectedEvent ? selectedOnly ? t('Selected attendees of :name', { name: selectedEvent.name }) : t('Everyone at :name', { name: selectedEvent.name }) : t('Choose an event'))
    : destination.kind === 'library' || destination.kind === 'collection' ? (selectedCollection?.shared ? t('Members of :name', { name: selectedCollection.name }) : t('Only you'))
      : persona ? t(':name’s privacy: :audience', { name: persona.display_name, audience: audienceLabel(persona.audience, persona.audience_user_ids.length) })
        : `${audienceLabel(audience, audienceUserIds.length)}${announce && !onlyMe ? ` · ${t('posted to the feed')}` : ''}`;
  const privacySub = target === null ? t('Choose where to submit') : destination.kind === 'event' ? eventUploadsRequireReview ? t('After review · event access decides this') : t('Event access decides this')
    : destination.kind === 'library' || destination.kind === 'collection' ? (selectedCollection?.shared ? t('The collection is shared') : t('Share the collection to let others see'))
      : t('Tap to change who can see these');

  // Remember a count, including files waiting to be checked. Progress events
  // do not write storage. Server rows always determine what may be submitted.
  const selectedCount = grid.tiles.filter((tile) => tile.status !== 'skipped').length;
  const remainingSelection = Math.max(selectedCount, restored?.selected ?? 0);
  const planned = remainingSelection + (restored?.submitted ?? 0) + grid.alreadySubmitted;
  // Continuing from device storage alone does not create a server batch.
  const recorded = grid.tiles.some((tile) => tile.media || tile.reservation) || !!restored?.submitted || grid.alreadySubmitted > 0;
  useEffect(() => {
    if (submitted || !selectedCount) forgetUpload(grid.batch);
    else rememberUpload(grid.batch, planned, recorded);
  }, [grid.batch, selectedCount, planned, recorded, submitted]);
  const { closeLocal } = grid;
  useEffect(() => {
    if (submitted) closeLocal();
  }, [submitted, closeLocal]);

  const loadOffer = (alive: () => boolean = () => true): void => {
    setRestoreFailed(false);
    void findRecovery().then((result) => {
      if (alive()) setRecovery(result);
    }).catch(() => { if (alive()) setRestoreFailed(true); });
  };
  useEffect(() => {
    let alive = true;
    loadOffer(() => alive);
    return () => { alive = false; };
  }, []);

  // A share from another app arrives once.
  useEffect(() => {
    if (!sharedFiles?.length || acceptedShare.current === sharedFiles) return;
    acceptedShare.current = sharedFiles;
    void grid.addFiles(sharedFiles);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- only a new share adds files
  }, [sharedFiles]);

  // The browser's own prompt for a tab close or swipe back.
  useEffect(() => {
    if (!unsaved) return;
    const warn = (event: BeforeUnloadEvent): void => { if (leaving.current) return; event.preventDefault(); event.returnValue = ''; };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [unsaved]);

  // A reason popover closes on Escape or a click elsewhere.
  useEffect(() => {
    if (reasonFor === null || compact) return;
    const close = (event: KeyboardEvent | globalThis.MouseEvent): void => {
      if (event instanceof KeyboardEvent ? event.key === 'Escape' : !(event.target instanceof Element && event.target.closest('[data-upload-reason]'))) setReasonFor(null);
    };
    document.addEventListener('keydown', close);
    document.addEventListener('mousedown', close);
    return () => { document.removeEventListener('keydown', close); document.removeEventListener('mousedown', close); };
  }, [reasonFor, compact]);

  const addFiles = (files: File[], paths?: Map<File, string>): void => {
    if (files.length === 0 || submitted || submitting || working) return;
    setFolderNotice('');
    setRecovery(null);
    void grid.addFiles(files, paths).catch(() => toast.error(t('Could not read these files. Try choosing them again.')));
  };

  const addFolders = async (selection: Promise<FolderSelection>): Promise<void> => {
    const scan = ++scanGeneration.current;
    setScanning(true);
    setFolderNotice('');
    try {
      const { files, paths, skipped, unreadable } = await selection;
      if (scanGeneration.current !== scan) return;
      addFiles(files, paths);
      setFolderNotice([
        files.length === 0 ? t('No supported photos or videos found.') : '',
        skipped ? tc('Skipped :count hidden, empty or unsupported file.|Skipped :count hidden, empty or unsupported files.', skipped) : '',
        unreadable ? tc('Could not read :count file or folder.|Could not read :count files or folders.', unreadable) : '',
      ].join(' ').trim());
    } catch {
      setFolderNotice(t('Could not read this folder. Try choosing the files directly.'));
    } finally {
      if (scanGeneration.current === scan) setScanning(false);
    }
  };

  const drop = (event: DragEvent<HTMLElement>): void => {
    event.preventDefault();
    setDragOver(false);
    if (compact || submitted || restriction || working || submitting || scanning) return;
    const folders = droppedFolders(event.dataTransfer);
    if (folders) void addFolders(folders);
    else addFiles(Array.from(event.dataTransfer.files ?? []));
  };

  const removeTiles = useCallback((ids: number[]): void => {
    if (submitting || working) return;
    setResumed((previous) => previous && previous.batch === grid.batch
      ? { ...previous, selected: Math.max(0, previous.selected - ids.length) }
      : previous);
    if (reasonFor !== null && ids.includes(reasonFor)) setReasonFor(null);
    void remove(ids).catch((error: unknown) => toast.error(typeof error === 'string' ? error : t('Could not delete an uploaded file. It stays private in Your media.')));
  }, [remove, submitting, working, reasonFor, grid.batch]);

  const activate = useCallback((tile: GridTile): void => {
    if (selecting) {
      setSelected((ids) => ids.includes(tile.id) ? ids.filter((id) => id !== tile.id) : [...ids, tile.id]);
      return;
    }
    if (tile.status === 'skipped') setReasonFor((open) => open === tile.id ? null : tile.id);
    else if (tile.status === 'failed' && tile.file && !submitted && !submitting) retry([tile.id]);
  }, [retry, selecting, submitted, submitting]);

  /** Back, Start over and Stop ask first while files are uploaded but not submitted. */
  const requestLeave = (event: MouseEvent<HTMLAnchorElement>): void => {
    if (submitting || working) { event.preventDefault(); return; }
    if (!unsaved) return;
    event.preventDefault();
    setConfirm({ kind: 'leave', href: back.href });
  };

  const startOver = (): void => {
    if (working || submitting) return;
    if (!unsaved) {
      forgetUpload(grid.batch);
      grid.reset();
      requestIds.current.clear();
      setSubmitWarning('');
      setSubmitted(null);
      setFolderNotice('');
      return;
    }
    setConfirm({ kind: 'clear' });
  };

  const discard = async (then?: () => void): Promise<void> => {
    setWorking(true);
    try {
      scanGeneration.current++;
      setScanning(false);
      await grid.discard();
      forgetUpload(grid.batch);
      requestIds.current.clear();
      setSubmitWarning('');
      setConfirm(null);
      setFolderNotice('');
      then?.();
    } catch (error) {
      grid.resume();
      toast.error(typeof error === 'string' ? error : t('Could not discard the uploads. They stay private in Your media.'));
    } finally {
      setWorking(false);
    }
  };

  const leaveKeepingPrivate = async (href: string): Promise<void> => {
    setWorking(true);
    leaving.current = true;
    scanGeneration.current++;
    await grid.halt();
    openPage(href);
  };

  const continueBatch = async (batch: UnsubmittedBatch): Promise<void> => {
    const unassigned = batch.destination.kind === 'unassigned';
    const next: MediaUploadDestination | null = unassigned
      ? (collections && !events?.length ? { kind: 'collection', ulid: null } : { kind: 'event', ulid: null })
      : pageDestination(batch.destination);
    if (next === null) {
      toast.error(t('That upload’s destination is no longer available. Discard it, or submit its files from Your media.'));
      return;
    }
    setWorking(true);
    try {
      const { items, summary } = await fetchBatchMedia(batch.upload_batch);
      const already = summary?.submitted_count ?? batch.submitted_count ?? 0;
      const kept = recovery?.local?.batch === batch.upload_batch ? recovery.local : null;
      const localRemainder = kept && summary && canContinueEmptyBatch(summary) && kept.unreserved > 0;
      if (items.length === 0 && !localRemainder) {
        const owner = pageOwnerId();
        if (kept && owner !== null) await closeLocalBatch(owner, batch.upload_batch);
        forgetUpload(batch.upload_batch);
        setRecovery({ batch: null, finished: already, unreserved: 0, local: null });
        if (!already) toast.info(t('No files remain in this upload.'));
        return;
      }
      if (summary && (summary.destination.kind !== batch.destination.kind || summary.destination.ulid !== batch.destination.ulid)) {
        loadOffer();
        toast.error(t('The destination changed. Check it before continuing.'));
        return;
      }
      if (next.kind === 'profile') {
        // Never silently default a private selection to Everyone on reload.
        setAudience('specific');
        setAudienceUserIds([]);
        setAnnounce(false);
        setDiscoverable(false);
      }
      const selected = localRemainder ? kept.unreserved : batch.not_submitted_count + (recovery?.unreserved ?? 0);
      setResumed({ batch: batch.upload_batch, submitted: already, selected, reselectNames: [] });
      onDestinationChange(next);
      grid.adopt(batch.upload_batch, items, unassigned, already);
      setRecovery(null);
      if (kept && !summary?.discarded) {
        // Files kept on this device continue without the picker.
        const names = await grid.restoreLocal(new Map(items.map((item) => [item.id, item.upload_status === 'ready'])));
        setResumed((previous) => previous?.batch === batch.upload_batch ? { ...previous, reselectNames: names } : previous);
      }
    } catch (error) {
      toast.error(typeof error === 'string' ? error : t('Could not load those uploads. Try again.'));
    } finally {
      setWorking(false);
    }
  };

  /** Recheck any known batch and its original destination before restoring local files. */
  const continueLocal = async (local: LocalRecovery): Promise<void> => {
    if (local.emptyBatch) return continueBatch(local.emptyBatch);
    setWorking(true);
    try {
      setResumed({ batch: local.batch, submitted: 0, selected: local.stored + local.named, reselectNames: [] });
      grid.adopt(local.batch, [], true, 0);
      setRecovery(null);
      const names = await grid.restoreLocal(null);
      setResumed((previous) => previous?.batch === local.batch ? { ...previous, reselectNames: names } : previous);
    } finally {
      setWorking(false);
    }
  };

  const clearLocalCopies = (): void => {
    void grid.clearLocal().then((cleared) => {
      if (!cleared) {
        toast.error(t('Could not clear local copies. Try again.'));
        return;
      }
      setRecovery((previous) => previous && { ...previous, local: null });
      toast.success(t('Local copies cleared. Uploaded files are kept.'));
    });
  };

  const submit = async (): Promise<void> => {
    if (submitDisabled || target === null) return;
    setSubmitCount(0);
    grid.freeze(true);
    let confirmed = 0;
    let finished = false;
    try {
      let send = ulids;
      // A file finished by an earlier attempt may not have reported its ulid.
      if (unknown.length > 0) {
        const { items: rows } = await fetchBatchMedia(grid.batch);
        const recovered = rows.filter((row) => unknown.includes(row.id) && row.upload_status === 'ready');
        if (recovered.length !== unknown.length) throw new Error(t('Could not confirm every upload. Reload to resume this batch.'));
        send = [...new Set([...send, ...recovered.map((row) => row.ulid)])];
      }
      rememberUpload(grid.batch, planned, true);
      const count = await submitUploads({
        uploadBatch: grid.batch,
        requestIds: requestIds.current,
        destination: target,
        confirmShared: selectedCollection?.shared === true,
        profile: isProfile ? { characterId, audience, audienceUserIds, discoverable: discoverable && !(characterId === null && onlyMe), announce: announce && !onlyMe, interestIds } : null,
        ulids: send,
      }, (done) => { confirmed = done; setSubmitCount(done); });
      setSubmitWarning('');
      setSubmitted({ count, skipped: skippedCount });
      setSelecting(false);
      finished = true;
    } catch (error) {
      // Refused because the site turned this destination off: pause and
      // explain. Nothing more is submitted, here or anywhere else.
      const unavailable = await destinationUnavailable(target);
      if (unavailable !== null) {
        grid.pauseForDestination(unavailable);
        if (confirmed > 0) setSubmitWarning(tc(':count file confirmed before it was turned off. The rest stay private in Your media.|:count files confirmed before it was turned off. The rest stay private in Your media.', confirmed));
        return;
      }
      if (requestIds.current.size > 0) {
        const progress = confirmed ? `${tc(':count file confirmed.|:count files confirmed.', confirmed)} ` : '';
        setSubmitWarning(progress + t('Some files may already be shared. Retry with the same settings to finish. Discard only removes files still awaiting submission.'));
      }
      toast.error(typeof error === 'string' ? error : error instanceof Error ? error.message : t('Could not submit. Try again.'));
    } finally {
      setSubmitCount(null);
      if (!finished) {
        grid.freeze(false);
        // Leave out whatever the server already committed; the owner submits the rest.
        if (requestIds.current.size > 0) grid.recheck(false);
      }
    }
  };

  if (restriction) return <RestrictionNotice restriction={restriction} />;

  const reasonTile = reasonFor === null ? undefined : tiles.find((tile) => tile.id === reasonFor);
  const reason = reasonTile ? skipReason(reasonTile, place, library.yours) : null;
  const eventsOnly = grid.started && !!selectedEvent;
  const canSwitchEvent = eventsOnly && !restored?.submitted && (events?.length ?? 0) > 1;
  const locked = (grid.started && chosen && !canSwitchEvent) || submitting || submitted !== null || !!submitWarning;
  const verb = isProfile ? tc('Post :count file|Post :count files', expected) : compact ? tc('Add :count file|Add :count files', expected) : tc('Add :count file to :place|Add :count files to :place', expected, { place });
  const submitLabel = eventCheck.checking ? t('Checking event…') : submitting ? t('Submitting :submit_count of :expected…', { submit_count: submitCount, expected }) : busy && compact ? t('Waiting for uploads…') : verb;
  const submitDisabled = busy || eventCheck.checking || eventCheck.failed || working || submitting || target === null || ulids.length + unknown.length === 0
    || grid.notice === 'sign-in' || grid.notice === 'account' || grid.notice === 'destination';
  const left = activeCount + waitingCount;
  const chooseBeforeSubmit = target === null && tiles.length > 0;
  const needsEvent = target === null && destination.kind === 'event';
  const noEvents = needsEvent && !events?.length;
  const eventIntro = noEvents
    ? t('You can upload privately now. Ask an organizer for event access to share your files.')
    : t('Upload now and choose an event later. Only you can see your files until you press Add.');
  const submitNote = eventCheck.checking ? t('Checking for files already in this event…') : busy
    ? compact ? t('You can submit when uploading finishes (:left left).', { left }) : hasVideo ? t('Available when uploading finishes (:left left). Videos can keep processing after you submit.', { left }) : t('Available when uploading finishes (:left left).', { left })
    : hasVideo && ulids.length > 0 ? t('Videos keep processing after you submit.') : '';

  const progressTitle = submitting ? submitLabel : submitted ? tc('Added :count file to :place|Added :count files to :place', submitted.count, { place })
    : busy && !online ? t('Offline · waiting to reconnect')
    : grid.reconciling === 'checking' ? t('Checking uploads…') : grid.reconciling === 'resuming' ? t('Resuming…')
    : busy ? (compact ? t('Uploading :uploaded_count of :number', { uploaded_count: uploadedCount, number: counted.length }) : tc('Uploading :count file|Uploading :count files', counted.length))
      : eventCheck.checking ? t('Checking event…') : counted.length === 0 ? t('Nothing new to upload')
        : `${t(':uploaded of :total uploaded', { uploaded: uploadedCount, total: counted.length })}${compact && failedCount ? ` · ${tc(':count failed', failedCount)}` : ''}`;
  const progressSub = submitted
    ? (destination.kind === 'library' || (destination.kind === 'collection' && !selectedCollection?.shared) ? t('Only you can see them.')
      : `${(isProfile ? !skipReview : destination.kind === 'event' ? eventUploadsRequireReview : !skipReview) ? t('Visible after review') : t('Shared')}${hasVideo ? ` · ${t('videos finish processing in the background')}` : ''}`)
    : eventCheck.failed || eventCheck.checking ? '' : busy ? (target === null ? t('Uploading privately. Keep this page open.') : t('Keep this page open'))
      : counted.length === 0 ? (ulids.length > 0 ? t('Files you added before can still be submitted') : '')
        : chooseBeforeSubmit ? t('Only you can see these files.') : failedCount ? tc('Ready to submit · :count failed', failedCount) : t('Ready to submit');
  const counts: { label: string; value: string }[] = submitted
    ? [{ label: t('Added'), value: String(submitted.count) }, { label: t('Skipped'), value: String(submitted.skipped) }]
    : busy
      ? [{ label: t('Uploaded'), value: String(uploadedCount) }, { label: t('In progress'), value: String(activeCount) }, { label: t('Waiting'), value: String(waitingCount) }, { label: t('Skipped'), value: tc(':count so far', skippedCount) }]
      : [{ label: t('Uploaded'), value: String(uploadedCount) }, ...(failedCount ? [{ label: t('Failed'), value: String(failedCount) }] : []), { label: t('Skipped'), value: String(skippedCount) }];
  const done = submitted !== null || (!busy && counted.length > 0);
  const progressBar = <>
    <svg aria-hidden="true" viewBox="0 0 100 6" preserveAspectRatio="none" className={cn('w-full overflow-hidden rounded-full', compact ? 'h-1' : 'h-1.5')}>
      <rect width="100" height="6" className="fill-muted" />
      <rect width={submitted ? 100 : Math.round(percent)} height="6" className={done ? 'fill-green-700' : 'fill-foreground'} />
    </svg>
    {estimate && <p aria-live="off" className="mt-1 text-xs tabular-nums text-muted-foreground">{estimate}</p>}
  </>;
  const doneMark = <span className="flex size-7 flex-none items-center justify-center rounded-full bg-green-100 text-green-700"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg></span>;

  const profileControls = isProfile ? <div className="grid gap-4">
    {persona && <p className="rounded-md bg-muted px-3 py-2 text-sm">{t(':name\'s privacy setting applies: :audience. Change it on :name\'s profile.', { name: persona.display_name, audience: audienceLabel(persona.audience, persona.audience_user_ids.length) })}</p>}
    {characterId === null && <AudienceField audience={audience} onAudienceChange={setAudience} selectedUserIds={audienceUserIds} onSelectedUserIdsChange={setAudienceUserIds}
      disabled={submitting} specificRelationship="mutuals" offerOnlyMe />}
    {!onlyMe && <fieldset className="grid gap-3">
      <legend className="mb-1 text-sm font-medium">{t('Where it shows up')}</legend>
      <div className="grid gap-0.5 text-sm">
        <label className="flex min-h-6 items-center gap-2"><input type="checkbox" checked={announce} onChange={(event) => setAnnounce(event.target.checked)} disabled={submitting} aria-describedby="upload-feed-help" />{t('Post to the feed')}</label>
        <p id="upload-feed-help" className="pl-6 text-muted-foreground">{ownerName === null ? t('Adds a feed post and notifies your followers who can see it. This doesn\'t change who can see it.') : t('Adds a feed post and notifies :name\'s followers who can see it. This doesn\'t change who can see it.', { name: ownerName })}</p>
      </div>
      {characterId === null && <div className="grid gap-0.5 text-sm">
        <label className="flex min-h-6 items-center gap-2"><input type="checkbox" checked={discoverable} onChange={(event) => setDiscoverable(event.target.checked)} disabled={submitting} aria-describedby="upload-explore-help" />{t('Show in Explore')}</label>
        <p id="upload-explore-help" className="pl-6 text-muted-foreground">{t('Otherwise people find it on your profile or by direct link.')}</p>
      </div>}
    </fieldset>}
    <div className="grid gap-1">
      <span className="text-sm">{t('Interests')}</span>
      <InterestPicker value={interestIds} onChange={setInterestIds} disabled={submitting} />
    </div>
  </div> : <div>
    <div className="mb-1 font-semibold">{t('Who can see these?')}</div>
    <p className="text-sm text-muted-foreground">{privacyText}</p>
  </div>;

  const fileInputs = <>
    <input ref={filesRef} type="file" accept={ACCEPT} multiple className="sr-only" tabIndex={-1} aria-hidden="true"
      onChange={(event) => { setPicker(null); const files = Array.from(event.target.files ?? []); event.target.value = ''; addFiles(files); }} />
    {!compact && 'webkitdirectory' in HTMLInputElement.prototype && <input type="file" hidden multiple
      ref={(input) => { folderRef.current = input; if (input) input.webkitdirectory = true; }}
      onChange={(event) => { setPicker(null); const files = Array.from(event.target.files ?? []); event.target.value = ''; if (files.length) void addFolders(Promise.resolve(pickedFolder(files))); }} />}
  </>;
  const openPicker = (input: HTMLInputElement | null): void => {
    if (!input) return;
    // Start the wake request before opening the picker. Never await permission:
    // the browser must still see the user's tap when click() runs.
    flushSync(() => setPicker(input));
    input.click();
  };
  const chooseFiles = (): void => openPicker(filesRef.current);
  const chooseFolder = (): void => openPicker(folderRef.current);
  const folderPicker = !compact && 'webkitdirectory' in HTMLInputElement.prototype;
  const tipsLink = <><button type="button" onClick={() => setTipsOpen(true)} aria-haspopup="dialog" className="inline-flex items-center gap-1 align-baseline text-blue-600 hover:text-blue-800 dark:text-blue-400">
    <CircleHelp aria-hidden="true" className="size-3.5 self-center" strokeWidth={2.2} /><span className="underline underline-offset-[3px]">{t('Tips')}</span>
  </button> <a className="underline" href="/uploads/agent" target="_blank" rel="noopener noreferrer">{t('Connect an agent')}</a></>;

  const pending = offer?.pending_count ?? 0;
  const ready = (offer?.not_submitted_count ?? 0) - pending;
  const reselect = restored ? Math.max(0, restored.selected - selectedCount) : recovery?.unreserved ?? 0;
  const unfinished = tiles.filter((tile) => tile.status === 'failed' && !tile.file);
  const showReselect = !busy && (unfinished.length > 0 || reselect > 0);
  const localOffer = recovery?.local ?? null;
  const localOnly = tiles.length === 0 && localOffer !== null && !localOffer.onServer ? localOffer : null;
  const showRecovery = restored ? restored.submitted > 0 || isProfile || showReselect : !offer && !localOnly && !tiles.length && reselect > 0;
  const notKept = restored && reselect > 0 ? restored.reselectNames : [];
  // Unfinished files with a file on hand: the ones a closed page would lose unless kept here.
  const unsent = tiles.filter((tile) => tile.file !== null && (isBusy(tile) || tile.status === 'failed')).length;
  const localNote = !submitted && grid.local.stored > 0
    ? <LocalCopiesNote stored={grid.local.stored} bytes={grid.local.bytes} rest={unsent > grid.local.stored} disabled={working || submitting} onClear={clearLocalCopies}
      background={grid.background.available} finishedInBackground={grid.background.finished} />
    : null;
  const debugReadout = debugMode && <UploadDebugReadout mode={debugMode} tiles={tiles} kept={grid.local} stats={grid.localStats}
    className={compact ? 'mx-4 mb-3' : 'mb-4'} />;
  const resumeOffer = !submitted && <>
    {tiles.length === 0 && restoreFailed && <p role="alert" className="mb-3 px-4 text-sm">
      {t('Couldn’t check for unfinished uploads.')}{' '}<button type="button" className="underline" onClick={() => loadOffer()}>{t('Try again')}</button>
    </p>}
    {tiles.length === 0 && !!recovery?.finished && <p role="status" className="mb-3 px-4 text-sm">{tc(':count file already submitted. No files remain in that batch.|:count files already submitted. No files remain in that batch.', recovery.finished)}</p>}
    {tiles.length === 0 && offer && <section aria-label={t('Not submitted')} className={cn('flex flex-wrap items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100', compact ? 'mx-4 mb-3' : 'mb-4')}>
      <div className="min-w-0 flex-[1_1_16rem]">
        <p className="font-semibold">{pending || offer.submitted_count
          ? [offer.submitted_count && tc(':count already submitted', offer.submitted_count), t(':ready uploaded privately', { ready }), pending && tc(':count unfinished', pending)].filter(Boolean).join(' · ')
          : tc('You have :count uploaded file you haven’t submitted|You have :count uploaded files you haven’t submitted', ready)}</p>
        <p>{offer.destination.name ? t('Meant for :name. Continue to review the remaining files before submitting.', { name: offer.destination.name }) : t('Continue to review the remaining files before submitting.')}</p>
        {!!localOffer?.stored && localOffer.batch === offer.upload_batch && <p>{tc(':count file saved on this device continue without choosing it again.|:count files saved on this device continue without choosing them again.', localOffer.stored)}</p>}
        {!!reselect && <p>{tc('Up to :count more file may still need to be selected again.|Up to :count more files may still need to be selected again.', reselect)}</p>}
      </div>
      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" disabled={working} onClick={() => void continueBatch(offer)}>{t('Continue')}</Button>
        {localOffer?.batch === offer.upload_batch && <Button type="button" size="sm" variant="outline" disabled={working} onClick={clearLocalCopies}>{t('Clear local copies')}</Button>}
        {!working && <DiscardUnsubmittedButton count={offer.not_submitted_count} uploadBatch={offer.upload_batch} label={t('Discard')} onDiscarded={() => {
          forgetUpload(offer.upload_batch);
          const owner = pageOwnerId();
          if (owner !== null) void closeLocalBatch(owner, offer.upload_batch);
          setRecovery(null);
          loadOffer();
        }} />}
      </div>
    </section>}
    {localOnly && <section aria-label={t('Saved on this device')} className={cn('flex flex-wrap items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100', compact ? 'mx-4 mb-3' : 'mb-4')}>
      <div className="min-w-0 flex-[1_1_16rem]">
        {localOnly.emptyBatch ? <p>{tc('Continue to recover :count file from this device. You may need to choose some files again.|Continue to recover :count files from this device. You may need to choose some files again.', localOnly.unreserved)}</p> : <>
          <p className="font-semibold">{localOnly.stored ? tc(':count file saved on this device didn’t finish uploading|:count files saved on this device didn’t finish uploading', localOnly.stored) : t('An upload on this device didn’t start')}</p>
          <p>{localOnly.stored ? `${t('Continue to upload them privately without choosing them again.')} ` : ''}{localOnly.named ? tc(':count other file will need to be chosen again.|:count other files will need to be chosen again.', localOnly.named) : ''}</p>
        </>}
      </div>
      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" disabled={working} onClick={() => void continueLocal(localOnly)}>{t('Continue')}</Button>
        <Button type="button" size="sm" variant="outline" disabled={working} onClick={clearLocalCopies}>{t('Clear local copies')}</Button>
      </div>
    </section>}
    {showRecovery && <div className="mb-3 mx-4 rounded-lg bg-muted px-4 py-3 text-sm">
      {!!restored?.submitted && <p>{tc(':count file already submitted. Only the remaining files are shown.|:count files already submitted. Only the remaining files are shown.', restored.submitted)}</p>}
      {restored && isProfile && <p>{t('Review your posting identity and audience again before submitting.')}</p>}
      {showReselect && <>
        <p>{reselect > 0 ? t('Choose the unfinished files again (up to :number). You can select the whole set again. Completed uploads are checked for duplicates.', { number: unfinished.length + reselect }) : t('Choose the unfinished files again. You can select the whole set again. Completed uploads are checked for duplicates.')}</p>
        {unfinished.length > 0 && <details><summary className="cursor-pointer">{tc(':count unfinished transfer|:count unfinished transfers', unfinished.length)}</summary>
          <ul className="max-h-40 overflow-y-auto break-all">{unfinished.map((tile) => <li key={tile.id}>{tile.name}</li>)}</ul></details>}
        {notKept.length > 0 && <details><summary className="cursor-pointer">{tc(':count file not saved on this device|:count files not saved on this device', notKept.length)}</summary>
          <ul className="max-h-40 overflow-y-auto break-all">{notKept.map((name, index) => <li key={`${index}:${name}`}>{name}</li>)}</ul></details>}
        <Button type="button" className="mt-2" variant="outline" disabled={working || submitting} onClick={chooseFiles}>{t('Reselect files')}</Button>
      </>}
    </div>}
  </>;

  // Keep one picker within reach even when the first upload is many rows above.
  const destinationPicker = <div className="min-w-0">
    <UploadDestinationPicker destination={destination} profile={!eventsOnly && profile !== null} events={events}
      collections={eventsOnly ? null : collections}
      disabled={locked || working} onChange={onDestinationChange} />
    {chooseBeforeSubmit && <p className="mt-1.5 text-sm text-muted-foreground">
      {noEvents ? t('No events are available. Ask an organizer for access. Your files are private.')
        : needsEvent ? t('Choose an event. Your files stay private until you press Add.')
          : t('Choose where to submit. Until then, only you can see these files.')}
    </p>}
    {!compact && !eventsOnly && locked && !submitted && <p className="mt-1 text-xs text-muted-foreground">{t('To change where these go, start over.')}</p>}
  </div>;

  const emptyState = compact
    ? <div className="flex flex-col items-center gap-2 px-7 py-16 text-center">
      <Grid2x2Plus aria-hidden="true" className="size-11 text-zinc-500" strokeWidth={1.5} />
      <div className="mt-1 text-lg font-semibold">{t('Add photos & videos')}</div>
      <p className="text-sm text-muted-foreground">{needsEvent ? eventIntro : isProfile ? t('Uploads start when your phone finishes preparing the files. Nothing is shared until you tap Post.') : t('Uploads start when your phone finishes preparing the files. Nothing is shared until you tap Add.')} {tipsLink}</p>
      <Button type="button" className="mt-3.5 h-12 w-full rounded-xl text-base" onClick={chooseFiles}>{t('Choose photos & videos')}</Button>
      <p className="text-sm text-muted-foreground" role="status">
        {picker ? t('Waiting for your selection. Your phone may still be downloading photos.')
          : t('Photos in iCloud or other cloud storage may need to download first. Start with a few, then tap Add more.')}
      </p>
      {holdScreen && <UploadWakeStatus state={screenWake} compact />}
    </div>
    : <div className="flex flex-1 flex-col items-center justify-center gap-1.5 px-6 py-12 text-center">
      <Grid2x2Plus aria-hidden="true" className="size-10 text-zinc-500" strokeWidth={1.5} />
      <div className="mt-1.5 text-lg font-semibold">{t('Drop photos, videos or folders here')}</div>
      <div className="text-sm text-muted-foreground">{t('HEIC, JPEG, PNG, WebP, AVIF, MP4, MOV · originals are kept · subfolders included')}</div>
      <div className="mt-3 flex flex-wrap justify-center gap-2">
        <Button type="button" className="min-h-11" onClick={chooseFiles}>{t('Choose files')}</Button>
        {folderPicker && <Button type="button" variant="outline" className="min-h-11" onClick={chooseFolder}>{t('Choose a folder')}</Button>}
      </div>
    </div>;

  const caption = `${tc(':count file|:count files', tiles.length)}${skippedCount ? compact ? ` · ${tc(':count skipped', skippedCount)}` : ` · ${t('tap a skipped file to see why')}` : ''}`;
  const tileCount = tiles.length + (!selecting && !submitted ? 1 : 0);
  const tileGrid = <WindowedTileList layout={compact ? 'compact-upload' : 'upload'} count={tileCount} itemKey={(index) => tiles[index]?.id ?? 'add'} expanded={tiles.findIndex((tile) => tile.id === reasonFor)}>
    {(index) => {
      const tile = tiles[index];
      if (!tile) return (
        <button type="button" onClick={chooseFiles} aria-label={compact ? t('Add more photos and videos') : t('Add more files')}
          className={cn('flex aspect-square w-full flex-col items-center justify-center gap-1 text-[13px] text-muted-foreground', compact ? 'bg-muted' : 'rounded-md border-[1.5px] border-dashed bg-muted/40')}>
          <Plus aria-hidden="true" className="size-6" strokeWidth={1.8} />{t('Add more')}
        </button>
      );
      const tileReason = !compact && reasonFor === tile.id && reason
        ? <div id={reasonId} data-upload-reason className="absolute left-0 top-[calc(100%+8px)] z-20 w-62 rounded-lg border bg-popover p-3.5 text-[13.5px] leading-snug text-popover-foreground shadow-xl">
          <div className="mb-0.5 font-semibold">{reason.title}</div>
          <div className="text-muted-foreground">{reason.text}</div>
          {reason.href && <a href={reason.href} className="mt-1.5 inline-block font-medium underline underline-offset-4">{t('View the one already there')}</a>}
        </div>
        : undefined;
      return <UploadGridTile tile={tile} compact={compact} submitted={submitting || submitted !== null} selecting={selecting}
        selected={selected.includes(tile.id)} expanded={!compact && reasonFor === tile.id} reasonId={reasonId}
        onActivate={activate} onRemove={removeTiles} reason={tileReason} />;
    }}
  </WindowedTileList>;
  const notices = <>
    {grid.pairing && <p role="status" className="px-4 text-sm">{t('Checking for Live Photos…')}</p>}
    {scanning && <p role="status" className="px-4 text-sm">{t('Reading folders…')}</p>}
    {folderNotice && <p role="status" className="px-4 text-sm text-muted-foreground">{folderNotice}</p>}
  </>;

  const reusing = tiles.some((tile) => tile.skip?.kind === 'duplicate' && tile.skip.match?.reusable && tile.skip.match.where !== 'not_submitted');
  const submitButton = submitted
    ? <Button asChild className={cn('w-full font-semibold', compact ? 'h-12 rounded-xl text-base' : 'h-12 rounded-[10px] text-base')}><a href={doneHref}>{t('View :place', { place })}</a></Button>
    : <>
      {eventCheck.failed && <div role="alert" className="text-sm">{t('Could not check this event for duplicates.')}{' '}<button type="button" className="underline" onClick={eventCheck.retry}>{t('Try again')}</button></div>}
      {inEvent.length > 0 && <p className="text-sm">
        {t(':number already in :place · :expected to add.', { number: inEvent.length, place, expected })}{inEvent.some((tile) => tile.media) ? ` ${t('Skipped drafts stay private in Your media.')}` : ''}
      </p>}
      {selectedEvent?.capture_window && <p className="text-sm text-muted-foreground">{t(':place only accepts photos and videos taken during it (:description). Files without a capture time are accepted.', { place, description: selectedEvent.capture_window.description })}</p>}
      {outsideWindow.length > 0 && <p className="text-sm">
        {tc(':count file taken outside :place won’t be added. Tap one to see when it was taken.|:count files taken outside :place won’t be added. Tap one to see when it was taken.', outsideWindow.length, { place })}{outsideWindow.some((tile) => tile.media) ? ` ${t('Skipped drafts stay private in Your media.')}` : ''}
      </p>}
      {reusing && <p className="text-sm">{t('Previously submitted files keep their existing privacy settings.')}</p>}
      {grid.choiceError && <p role="alert" className="text-sm">{t('Could not save the destination for resume. You can still submit here.')}</p>}
      {grid.notice === 'sign-in' && <p role="alert" className="text-sm">{tx('Your sign-in expired, so uploading is paused. Files not yet sent stay on this page. <a>Sign in</a> in a new tab, then come back here.', { a: (text) => <a className="underline" href="/login" target="_blank" rel="noopener noreferrer">{text}</a> })}{' '}<button type="button" className="underline" onClick={() => grid.recheck()}>{t('Check again')}</button></p>}
      {grid.notice === 'account' && <p role="alert" className="text-sm">{t('This browser is now signed in to a different account. Nothing more is uploaded from this page.')}</p>}
      {grid.notice === 'destination' && <div role="alert" className="space-y-1 text-sm">
        <p>{grid.destinationNotice ?? t('This destination is turned off on this site.')} {t('Uploading here is paused, and nothing was sent anywhere else.')}</p>
        <p>{tx('<a>Your media</a> keeps the files already uploaded.', { a: (text) => <a className="underline" href="/me/media">{text}</a> })}{' '}<button type="button" className="underline" onClick={() => grid.retry()}>{t('Try again')}</button></p>
      </div>}
      {grid.notice === 'check-failed' && <p role="alert" className="text-sm">{t('Couldn’t check your uploads with the server.')}{' '}<button type="button" className="underline" onClick={() => grid.recheck()}>{t('Try again')}</button></p>}
      {grid.alreadySubmitted > 0 && <p role="status" className="text-sm">{tc(':count file already submitted. Only the remaining files are shown.|:count files already submitted. Only the remaining files are shown.', grid.alreadySubmitted)}</p>}
      {submitWarning && <p role="alert" className="text-sm">{submitWarning}</p>}
      <Button type="button" disabled={submitDisabled} aria-describedby={submitNote ? 'upload-submit-note' : undefined} onClick={() => void submit()}
      className={cn('w-full font-semibold', compact ? 'h-12 rounded-xl text-base' : 'h-12 rounded-[10px] text-base')}>{submitLabel}</Button>
    </>;

  const dialogs = <>
    <Dialog open={tipsOpen} onOpenChange={setTipsOpen}>
      <DialogContent className="sm:max-w-[520px]">
        <DialogTitle className="pr-9 text-xl leading-tight">{t('Tips for large batches and iCloud photos')}</DialogTitle>
        <DialogDescription className="sr-only">{t('How to upload many photos and videos.')}</DialogDescription>
        <ul className="grid list-disc gap-2 pl-5 text-zinc-700 dark:text-zinc-300">
          <li>{tx('<b>iCloud is slow?</b> Your device may need to download originals before Vora receives them. Start with a few photos, then use Add more. You can leave Optimize iPhone Storage on.', { b: (text) => <b className="text-foreground">{text}</b> })}</li>
          <li>{tx('<b>Keep this page open.</b> Vora keeps your screen awake while files upload when your browser allows it.', { b: (text) => <b className="text-foreground">{text}</b> })}</li>
          <li>{tx('<b>Retrying is safe.</b> Files that already uploaded are kept and skipped.', { b: (text) => <b className="text-foreground">{text}</b> })}</li>
          <li>{tx('<b>Reloaded the page?</b> Choose the same files again. Videos pick up where they left off.', { b: (text) => <b className="text-foreground">{text}</b> })}</li>
          <li>{tx('<b>Whole folders work.</b> Drop a folder and its subfolders come too; files that aren’t photos or videos are skipped.', { b: (text) => <b className="text-foreground">{text}</b> })}</li>
        </ul>
        <div className="flex justify-end"><Button type="button" className="min-h-11" onClick={() => setTipsOpen(false)}>{t('Got it')}</Button></div>
      </DialogContent>
    </Dialog>
    {compact && <Dialog open={reasonTile !== undefined} onOpenChange={(open) => { if (!open) setReasonFor(null); }}>
      <DialogContent showCloseButton={false} className="bottom-0 left-0 top-auto max-w-full translate-x-0 translate-y-0 gap-3 rounded-b-none rounded-t-2xl px-5 pb-9 pt-2 sm:max-w-full">
        <span aria-hidden="true" className="h-1.5 w-9 justify-self-center rounded-full bg-zinc-300" />
        {reason && reasonTile && <>
          <div className="flex items-center gap-3">
            <span className="relative size-14 flex-none overflow-hidden rounded-lg bg-muted opacity-60">{reasonTile.thumbnailUrl && <img src={reasonTile.thumbnailUrl} alt="" className="size-full object-cover" />}</span>
            <div className="min-w-0"><DialogTitle className="text-lg leading-snug">{reason.title}</DialogTitle><div className="truncate text-sm text-muted-foreground">{reasonTile.name}</div></div>
          </div>
          <DialogDescription className="text-base text-zinc-700 dark:text-zinc-300">{reason.text}</DialogDescription>
          {reason.href && <Button asChild variant="outline" className="h-12 rounded-[10px] font-semibold"><a href={reason.href}>{t('View the one already there')}</a></Button>}
          <Button type="button" className="h-12 rounded-[10px] font-semibold" onClick={() => setReasonFor(null)}>{t('OK')}</Button>
        </>}
      </DialogContent>
    </Dialog>}
    {compact && <Dialog open={privacyOpen} onOpenChange={setPrivacyOpen}>
      <DialogContent showCloseButton={false} className="bottom-0 left-0 top-auto max-h-[85dvh] max-w-full translate-x-0 translate-y-0 gap-3 rounded-b-none rounded-t-2xl px-5 pb-9 pt-2 sm:max-w-full">
        <span aria-hidden="true" className="h-1.5 w-9 justify-self-center rounded-full bg-zinc-300" />
        <DialogTitle className="text-lg">{t('Who can see these?')}</DialogTitle>
        <DialogDescription className="sr-only">{t('Privacy for this upload, applied when you submit.')}</DialogDescription>
        {profileControls}
        <Button type="button" className="h-12 rounded-[10px] font-semibold" onClick={() => setPrivacyOpen(false)}>{t('Done')}</Button>
      </DialogContent>
    </Dialog>}
    <AlertDialog open={confirm !== null} onOpenChange={(open) => { if (!open && !working) setConfirm(null); }}>
      <AlertDialogContent className="sm:max-w-[440px]">
        <AlertDialogTitle className="text-xl">{confirm?.kind === 'stop' ? t('Stop uploading?') : confirm?.kind === 'clear' ? t('Start over?') : t('Leave this page?')}</AlertDialogTitle>
        <AlertDialogDescription className="text-zinc-700 dark:text-zinc-300">
          {busy ? `${tc(':count file is still uploading and won’t finish.|:count files are still uploading and won’t finish.', left)} ` : ''}
          {submitWarning || (privateCount === 0 ? (confirm?.kind === 'leave' ? t('Nothing has been submitted.') : t('Nothing is kept.'))
            : confirm?.kind === 'leave'
              ? tc('The :count file already uploaded hasn’t been submitted. Keep it private in Your media to submit later, or discard it.|The :count files already uploaded haven’t been submitted. Keep them private in Your media to submit later, or discard them.', privateCount)
              : tc('The :count file already uploaded hasn’t been submitted, so it’ll be discarded.|The :count files already uploaded haven’t been submitted, so they’ll be discarded.', privateCount))}
        </AlertDialogDescription>
        <div className={cn('flex gap-2', compact ? 'flex-col' : 'flex-wrap justify-end')}>
          <Button type="button" disabled={working} className={cn('min-h-11', compact && 'order-first')} onClick={() => setConfirm(null)}>{busy ? t('Keep uploading') : t('Stay here')}</Button>
          {confirm?.kind === 'leave' && confirm.href && <Button type="button" variant="outline" disabled={working} className="min-h-11" onClick={() => void leaveKeepingPrivate(confirm.href!)}>{submitWarning ? t('Leave and keep remaining files private') : t('Leave and keep private')}</Button>}
          <Button type="button" variant="outline" disabled={working} className="min-h-11 border-red-300 text-red-700 hover:text-red-800"
            onClick={() => {
              const href = confirm?.kind === 'leave' ? confirm.href : undefined;
              void discard(() => {
                setSubmitted(null);
                if (href) { leaving.current = true; openPage(href); }
              });
            }}>
            {working ? t('Discarding…') : confirm?.kind === 'stop' ? t('Stop and discard') : confirm?.kind === 'clear' ? t('Discard and start over') : t('Discard and leave')}
          </Button>
        </div>
      </AlertDialogContent>
    </AlertDialog>
  </>;

  if (compact) {
    return <div className="-mx-4 -my-6 flex min-h-dvh flex-col" onDragOver={(event) => event.preventDefault()} onDrop={(event) => event.preventDefault()}>
      {fileInputs}
      <div className="flex h-13 flex-none items-center gap-1 border-b px-2">
        <a href={back.href} onClick={requestLeave} aria-label={t('Back to :label', { label: back.label })} className="flex size-11 items-center justify-center"><ChevronLeft aria-hidden="true" className="size-5.5" strokeWidth={2.2} /></a>
        <h1 className="min-w-0 flex-1 text-balance text-center text-[17px] font-semibold leading-snug">{heading}</h1>
        {tiles.length > 0 && !submitted
          ? <button type="button" onClick={() => { setSelecting((on) => !on); setSelected([]); }} className="h-11 min-w-16 font-semibold text-blue-600">{selecting ? t('Done') : t('Select')}</button>
          : <span className="w-16" />}
      </div>
      <div className="flex-1 pb-80">
        {!chooseBeforeSubmit && !canSwitchEvent && <div className={cn('border-b px-4 py-2', locked && 'opacity-80')}>
          {isProfile && <UploadIdentityChips disabled={working || submitting || submitted !== null} />}
          {destinationPicker}
        </div>}
        {resumeOffer}
        {debugReadout}
        {tiles.length === 0 && !submitted ? emptyState : <>
          <div className="flex items-center justify-between px-4 pb-2 pt-2.5 text-[13px] text-muted-foreground">
            <span>{caption}</span>
            {!selecting && <button type="button" onClick={startOver} className="min-h-9 underline underline-offset-[3px]">{t('Start over')}</button>}
          </div>
          {tileGrid}
          {notices}
          {busy && <p className="mx-4 my-3 rounded-[10px] border border-amber-200 bg-amber-50 px-3 py-2.5 text-[13px] text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100">{t('Keep Vora open until uploading finishes. Switching apps may pause uploads. Check for files to retry or reselect when you return.')}</p>}
          {busy && <UploadReminderOptIn reminder={reminder} className="mx-4 mb-3" />}
          {localNote && <div className="mx-4 my-3">{localNote}</div>}
        </>}
      </div>
      {(tiles.length > 0 || submitted) && <div role="region" aria-label={t('Upload controls')} className="fixed inset-x-0 bottom-0 z-30 flex flex-col gap-2.5 border-t bg-background/95 px-4 pb-[max(1.875rem,env(safe-area-inset-bottom))] pt-2.5 shadow-[0_-6px_20px_rgba(0,0,0,0.06)]">
        {holdScreen && <UploadWakeStatus state={screenWake} compact />}
        {selecting ? <div className="flex items-center gap-3">
          <span className="flex-1 font-semibold">{selected.length ? tc(':count file selected|:count files selected', selected.length) : t('Tap files to remove')}</span>
          <Button type="button" variant="outline" disabled={selected.length === 0} className="min-h-11 border-red-300 px-4.5 font-semibold text-red-700"
            onClick={() => { removeTiles(selected); setSelected([]); setSelecting(false); }}>{t('Remove')}</Button>
        </div> : <>
          <div role="status" aria-live="polite" className="flex items-center gap-2.5">
            {done && doneMark}
            <div className="min-w-0 flex-1">
              <div className="flex justify-between gap-2 text-sm"><b className="truncate">{progressTitle}</b><span className="flex-none text-muted-foreground">{!submitted && skippedCount ? tc(':count skipped', skippedCount) : ''}</span></div>
              <div className="mt-1">{progressBar}</div>
            </div>
            {busy && !submitted && <Button type="button" variant="outline" className="min-h-10 flex-none px-3" onClick={() => setConfirm({ kind: 'stop' })}>{t('Stop')}</Button>}
            {!busy && retryable > 0 && !submitted && <Button type="button" variant="outline" className="min-h-10 flex-none px-3" disabled={submitting || working} onClick={() => grid.retry()}>{tc('Retry :count', retryable)}</Button>}
          </div>
          {chooseBeforeSubmit ? destinationPicker : <>
            {canSwitchEvent && !submitted && destinationPicker}
            {!submitted && <button type="button" onClick={() => { if (isProfile) setPrivacyOpen(true); }} aria-disabled={!isProfile}
              className="flex min-h-12 items-center gap-2.5 rounded-[10px] border bg-background px-3 py-2 text-left">
              <Eye aria-hidden="true" className="size-4.5 flex-none text-muted-foreground" strokeWidth={2} />
              <span className="min-w-0 flex-1 text-sm"><span className="block font-semibold">{privacyTitle}</span><span className="block truncate text-muted-foreground">{privacySub}</span></span>
              {isProfile && <ChevronLeft aria-hidden="true" className="size-4 rotate-180 text-muted-foreground" />}
            </button>}
            {submitButton}
            {submitNote && !submitted && <p id="upload-submit-note" className="-mt-1 text-center text-[12.5px] text-muted-foreground">{submitNote}</p>}
          </>}
        </>}
      </div>}
      {dialogs}
    </div>;
  }

  return <div>
    {fileInputs}
    <div className="mb-5 flex flex-wrap items-end gap-x-6 gap-y-4">
      <div className="min-w-0 flex-[1_1_420px]">
        <a href={back.href} onClick={requestLeave} className="text-sm text-muted-foreground hover:text-foreground">{t('← Back to :label', { label: back.label })}</a>
        <h1 className="mb-1 mt-2 break-words text-3xl font-bold leading-tight">{heading}</h1>
        <p className="text-muted-foreground">{needsEvent && !chooseBeforeSubmit ? eventIntro : t('Drop photos, videos or folders anywhere in the grid. They upload right away. Nothing is shared until you submit.')} {tipsLink}</p>
      </div>
    </div>
    {resumeOffer}
    {debugReadout}
    <div className="grid grid-cols-[minmax(0,1fr)_320px] items-start gap-6">
      <div className="flex min-w-0 flex-col gap-3">
        <section aria-label={t('Files')}
          onDragEnter={(event) => { event.preventDefault(); if (!submitted) setDragOver(true); }}
          onDragOver={(event) => event.preventDefault()}
          onDragLeave={(event) => { if (!(event.relatedTarget instanceof Node && event.currentTarget.contains(event.relatedTarget))) setDragOver(false); }}
          onDrop={drop}
          className={cn('relative flex min-h-[460px] flex-col rounded-[14px] bg-card', tiles.length === 0 && !submitted ? 'border-[1.5px] border-dashed' : 'border')}>
          {tiles.length === 0 && !submitted ? emptyState : <>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-b px-3.5 py-3">
              <div className="min-w-0 flex-[1_1_240px] text-sm text-muted-foreground">{caption}</div>
              <div className="flex flex-wrap gap-2">
                {!submitted && <Button type="button" variant="outline" onClick={chooseFiles}><Plus aria-hidden="true" />{t('Add files')}</Button>}
                {!submitted && folderPicker && <Button type="button" variant="outline" onClick={chooseFolder}>{t('Add folder')}</Button>}
                <Button type="button" variant="ghost" className="text-muted-foreground underline underline-offset-[3px]" onClick={startOver}>{t('Start over')}</Button>
              </div>
            </div>
            {tileGrid}
            {notices}
          </>}
          {dragOver && <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center gap-1 rounded-[14px] border-2 border-dashed border-blue-600 bg-blue-50/90 text-blue-900 dark:bg-blue-950/90 dark:text-blue-100">
            <Upload aria-hidden="true" className="size-9 text-blue-700" strokeWidth={1.6} />
            <div className="text-lg font-semibold">{t('Drop to add files')}</div>
            <div className="text-sm">{t('They start uploading as soon as you drop them.')}</div>
          </div>}
        </section>
      </div>
      <aside aria-label={t('Upload controls')} className="sticky top-4 flex max-h-[calc(100dvh-2rem)] min-w-0 flex-col gap-4 overflow-y-auto p-1">
        {isProfile && <UploadIdentityChips disabled={working || submitting || submitted !== null} />}
        {destinationPicker}
        {(tiles.length > 0 || submitted) && <div role="status" aria-live="polite" className="flex flex-col gap-2.5 rounded-[14px] border bg-card px-4 py-3.5 shadow-[0_10px_30px_rgba(0,0,0,0.10)]">
          <div className="flex items-center gap-2.5">
            {done && doneMark}
            <div className="min-w-0 flex-1">
              <div className="font-semibold">{progressTitle}</div>
              {progressSub && <div className="text-[13px] text-muted-foreground">{progressSub}</div>}
            </div>
          </div>
          {progressBar}
          <dl className="grid grid-cols-2 gap-x-3 gap-y-1 text-[13.5px]">
            {counts.map((count) => <div key={count.label} className="flex justify-between gap-2"><dt className="text-muted-foreground">{count.label}</dt><dd className="font-bold">{count.value}</dd></div>)}
          </dl>
          {localNote}
          {!submitted && !busy && retryable > 0 && <Button type="button" variant="outline" className="min-h-10" disabled={submitting || working} onClick={() => grid.retry()}>{tc('Retry :count failed', retryable)}</Button>}
          {!submitted && busy && <Button type="button" variant="outline" className="min-h-10" onClick={() => setConfirm({ kind: 'stop' })}>{t('Stop uploading')}</Button>}
          {!submitted && busy && <UploadReminderOptIn reminder={reminder} />}
        </div>}
        {holdScreen && <UploadWakeStatus state={screenWake} compact={false} />}
        {!needsEvent && !chooseBeforeSubmit && <section aria-label={t('Sharing')} className="flex flex-col gap-4 rounded-[14px] border bg-card p-4.5">
          {!submitted && profileControls}
          {!submitted && (inEvent.length === 0 || expected > 0) && <p className="rounded-[10px] border border-blue-200 bg-blue-50 px-3.5 py-3 text-sm text-blue-950 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100">{summary}</p>}
          <div className="relative flex flex-col">
            {busy && !submitted && !confirm && !tipsOpen && <div role="tooltip" id="upload-submit-tip" className="absolute bottom-[calc(100%+10px)] left-1/2 w-max max-w-65 -translate-x-1/2 rounded-lg bg-zinc-900 px-2.5 py-1.5 text-center text-[13px] leading-snug text-white">
              {t('Wait for uploads to finish')}<span aria-hidden="true" className="absolute -bottom-1.25 left-1/2 -ml-1.25 size-2.5 rotate-45 bg-zinc-900" />
            </div>}
            {submitButton}
          </div>
          {submitNote && !submitted && <p id="upload-submit-note" className="-mt-2 text-[13px] text-muted-foreground">{submitNote}</p>}
        </section>}
      </aside>
    </div>
    {dialogs}
  </div>;
}
