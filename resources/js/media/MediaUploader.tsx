import { type FormEvent, type ReactNode, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { AudienceField } from '@/community/AudienceField';
import { InterestPicker } from '@/components/interest-picker';
import { FileDropzone } from '@/components/media/FileDropzone';
import { UploadProgress } from '@/components/media/UploadProgress';
import { RestrictionNotice } from '@/components/restriction-notice';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogTrigger,
} from '@/components/ui/dialog';
import { useActiveIdentityId } from '@/identity';
import type { FolderSelection } from '@/media/folderSelection';
import { isClipCandidate, isStillCandidate, type LivePhotoPair, pairLivePhotos } from '@/media/livePhoto';
import { type Audience } from '@/media/types';
import { UploadIdentityChips } from '@/media/UploadIdentityChips';
import { discardUploadReservation, type MediaUploadDestination, UploadAttemptError, uploadMediaFile } from '@/media/uploadMediaFile';
import { type QueuedUpload,UploadQueue } from '@/media/UploadQueue';
import { uploadsSkipReview } from '@/media/uploadReview';
import { useScreenWakeLock } from '@/media/useScreenWakeLock';
import { useUploadQueue } from '@/media/useUploadQueue';
import { activeRestriction } from '@/restrictions';

/** A character the upload can be associated with (privacy is inherited from it). */
export interface CharacterOption {
  id: number;
  display_name: string;
  audience: Audience;
  audience_user_ids: number[];
}

export interface EventUploadOption {
  ulid: string;
  name: string;
  visibility: 'everyone' | 'specific';
}

const AUDIENCE_READERS: Record<Exclude<Audience, 'specific'>, (owner: string) => string> = {
  everyone: () => 'anyone signed in',
  followers: (owner) => `people who follow ${owner}`,
  mutuals: (owner) => `${owner === 'you' ? 'your' : `${owner}'s`} mutuals`,
};

/** A fresh batch id; null where the browser cannot make one (grouping then falls back to time). */
function newUploadBatchId(): string | null {
  return typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : null;
}

function sentenceStart(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1);
}

function audienceReaders(audience: Audience, pickedCount: number, owner: string): string {
  if (audience === 'specific') return pickedCount === 1 ? 'the person you picked' : `the ${pickedCount} people you picked`;
  return AUDIENCE_READERS[audience](owner);
}

const PERSONA_AUDIENCE_LABELS: Record<Exclude<Audience, 'specific'>, string> = {
  everyone: 'Everyone',
  followers: 'Followers',
  mutuals: 'Mutuals',
};

/** Some file pickers omit the type for a MOV, including an unpaired Live clip. */
function normalizeQueuedMovie(file: File): File {
  if ((file.type === '' || file.type === 'application/octet-stream') && /\.mov$/i.test(file.name)) {
    return new File([file], file.name, { type: 'video/quicktime', lastModified: file.lastModified });
  }
  return file;
}

function defaultTitleForFile(file: File): string {
  const lastDot = file.name.lastIndexOf('.');
  return lastDot > 0 ? file.name.slice(0, lastDot) : file.name;
}

interface MediaUploadDialogProps {
  /** Characters the upload can be attached to (privacy is inherited from them). */
  characters: CharacterOption[];
  /** Explicit profile identity; omit to use the navbar's active authoring identity. */
  defaultCharacterId?: number | null;
  /** Interests pre-selected from the user's last upload. */
  lastInterestIds: number[];
  /** Called after at least one upload completes, so the caller can refresh. */
  onUploaded: () => void;
  /** Label for the trigger button (defaults to "Upload media"). */
  triggerLabel?: ReactNode;
  triggerSize?: 'default' | 'sm';
  triggerVariant?: 'default' | 'outline';
  /** Defined (including null) for private Library uploads. */
  libraryCollectionUlid?: string | null;
  libraryShared?: boolean;
  doneHref?: string;
  /** Upload to an event, with access inherited from its attendee list. */
  eventUlid?: string | undefined;
  /** Presence keeps this flow in Event context, including when the list is empty. */
  eventOptions?: EventUploadOption[] | undefined;
  eventUploadsRequireReview?: boolean;
  /** Files shared to the app from another app; opens the dialog with them queued. */
  sharedFiles?: File[] | undefined;
  /** `page` renders the same uploader inline in two columns instead of behind a trigger. */
  presentation?: 'dialog' | 'page';
}

/**
 * The media upload flow as a self-contained dialog, or inline on the /upload
 * page. Media is uploaded *on* a profile (the user's own or one of their
 * characters), so this lives next to the profile container and is reused
 * wherever an owner can add media.
 */
export function MediaUploadDialog({
  characters,
  defaultCharacterId,
  lastInterestIds,
  onUploaded,
  triggerLabel = 'Upload media',
  triggerSize = 'default',
  triggerVariant = 'default',
  libraryCollectionUlid,
  libraryShared,
  doneHref,
  eventUlid,
  eventOptions,
  eventUploadsRequireReview = true,
  sharedFiles,
  presentation = 'dialog',
}: MediaUploadDialogProps) {
  const isPage = presentation === 'page';
  const uploadRestriction = activeRestriction('media.upload');
  const activeIdentityId = useActiveIdentityId();
  const isEvent = eventOptions !== undefined || eventUlid !== undefined;
  const isLibrary = !isEvent && libraryCollectionUlid !== undefined;
  const resolvedDefaultCharacterId = isLibrary || isEvent ? null : defaultCharacterId === undefined ? activeIdentityId : defaultCharacterId;
  // The page is always "open": that keeps the wake lock and identity re-scoping on.
  const [open, setOpen] = useState(isPage);
  const [selectedEventUlid, setSelectedEventUlid] = useState(eventUlid ?? '');
  const [batchStarted, setBatchStarted] = useState(false);
  // One id for every file this batch sends, retries included, so the feed
  // shows them as one update.
  const uploadBatchRef = useRef<string | null>(null);
  const [discarding, setDiscarding] = useState(false);
  // Selections still being checked for Live Photo pairs.
  const [scanning, setScanning] = useState(false);
  const [folderNotice, setFolderNotice] = useState('');
  const [pairing, setPairing] = useState(0);
  const nextIdRef = useRef(0);
  const acceptedSharedFilesRef = useRef<File[] | undefined>(undefined);
  const [characterId, setCharacterId] = useState(resolvedDefaultCharacterId === null ? '' : String(resolvedDefaultCharacterId));
  const [audience, setAudience] = useState<Audience>('everyone');
  const [audienceUserIds, setAudienceUserIds] = useState<number[]>([]);
  const [discoverable, setDiscoverable] = useState(true);
  const [announce, setAnnounce] = useState(true);
  const [uploadInterestIds, setUploadInterestIds] = useState<number[]>(lastInterestIds);
  const [uploading, setUploading] = useState(false);
  // Held for the whole dialog: picking (iCloud downloads) and uploading.
  const screenAwake = useScreenWakeLock(open);
  const [progress, setProgress] = useState(0);
  const selectedEvent = eventOptions?.find((option) => option.ulid === selectedEventUlid);
  const hasEvent = eventOptions === undefined ? selectedEventUlid !== '' : selectedEvent !== undefined;
  const checkUrl = isEvent ? (hasEvent ? `/api/events/${encodeURIComponent(selectedEventUlid)}/upload-duplicates` : null)
    : isLibrary ? '/api/library/upload-duplicates' : '/api/media/upload-duplicates';
  const { pending, selectionRef, updateQueue, updateItem, checkNext, skipped, skippedCount, unchecked, unverified } = useUploadQueue(checkUrl);
  const locked = uploading || discarding || batchStarted;
  const selecting = scanning || pairing > 0;
  const completed = pending.filter((item) => item.status === 'completed').length;
  const activeIndex = pending.findIndex((item) => item.status === 'preparing' || item.status === 'uploading');
  const activeItem = pending[activeIndex];
  const uploadLabel = activeItem ? `${activeItem.status === 'preparing' ? 'Preparing' : 'Uploading'} ${activeIndex + 1} of ${pending.length}: ${activeItem.file.name}` : 'Uploading…';
  const uploadAbortRef = useRef<AbortController | null>(null);
  // Uploads go to the profile this dialog was opened for (or the navbar's
  // active identity); a persona's own privacy setting then applies.
  const uploadPersona = characterId === '' ? undefined : characters.find((character) => String(character.id) === characterId);
  const uploaderName = characterId === '' ? null : uploadPersona?.display_name ?? 'a persona';
  const privacyKnown = characterId === '' || uploadPersona !== undefined;
  const effectiveAudience = uploadPersona?.audience ?? audience;
  const effectiveAudienceUserIds = uploadPersona?.audience_user_ids ?? audienceUserIds;
  const onlyMe = privacyKnown && effectiveAudience === 'specific' && effectiveAudienceUserIds.length === 0;
  const owner = uploaderName ?? 'you';
  const ownerPossessive = uploaderName === null ? 'your' : `${uploaderName}'s`;
  const plural = pending.length > 1;
  const skipReview = uploadsSkipReview();
  const sharingSummary = onlyMe
    ? `Only you can see ${plural ? 'these uploads' : 'this upload'}. Nothing is posted to the feed.`
    : [
      sentenceStart(`${skipReview ? '' : 'After review, '}${privacyKnown ? audienceReaders(effectiveAudience, effectiveAudienceUserIds.length, owner) : 'people allowed by its privacy setting'} can see ${plural ? 'these uploads' : 'this upload'} on ${ownerPossessive} profile.`),
      announce ? `${plural ? 'They are' : 'It is'} also posted to the feed.` : `${plural ? 'They are' : 'It is'} not posted to the feed.`,
      ...(characterId === '' ? [discoverable ? `${plural ? 'They are' : 'It is'} listed in Explore.` : `${plural ? 'They are' : 'It is'} not listed in Explore.`] : []),
    ].join(' ');

  // Re-scope to the active identity each time the dialog opens.
  useEffect(() => {
    if (open && !batchStarted) {
      setCharacterId(resolvedDefaultCharacterId === null ? '' : String(resolvedDefaultCharacterId));
    }
  }, [open, resolvedDefaultCharacterId, batchStarted]);

  useEffect(() => {
    if (open && !batchStarted) setSelectedEventUlid(eventUlid ?? '');
  }, [open, eventUlid, batchStarted]);

  useEffect(() => () => uploadAbortRef.current?.abort(), []);

  useEffect(() => {
    if (!uploading) return;
    const warn = (event: BeforeUnloadEvent): void => { event.preventDefault(); event.returnValue = ''; };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [uploading]);

  /**
   * Queue a selection, uploading each Live Photo's still and clip as one
   * item (in the still's place). Pairing reads only file headers.
   */
  const queueFiles = async (newFiles: File[], paths?: Map<File, string>): Promise<void> => {
    const queue = (files: File[], pairs: LivePhotoPair[] = []): void => {
      const clipFor = new Map(pairs.map((pair) => [pair.still, pair]));
      updateQueue((items) => [...items, ...files.map((file): QueuedUpload => {
        const pair = clipFor.get(file);
        return {
          id: nextIdRef.current++, file: normalizeQueuedMovie(file), title: defaultTitleForFile(file), status: 'queued', progress: 0, error: null, reservation: null,
          displayPath: paths?.get(file) ?? file.name,
          ...(pair ? { liveClip: { file: pair.clip, contentId: pair.contentId } } : {}),
        };
      })]);
    };
    // Most selections cannot hold a pair: queue them at once.
    if (!newFiles.some(isStillCandidate) || !newFiles.some(isClipCandidate)) {
      queue(newFiles);
      return;
    }
    setPairing((count) => count + 1);
    try {
      const { pairs, rest } = paths ? await pairLivePhotos(newFiles, undefined, paths) : await pairLivePhotos(newFiles);
      const kept = new Set([...rest, ...pairs.map((pair) => pair.still)]);
      queue(newFiles.filter((file) => kept.has(file)), pairs);
    } finally {
      setPairing((count) => count - 1);
    }
  };

  const addFolders = async (selection: Promise<FolderSelection>): Promise<void> => {
    setScanning(true);
    setFolderNotice('');
    try {
      const { files, paths, skipped, unreadable } = await selection;
      await queueFiles(files, paths);
      setFolderNotice([
        files.length === 0 ? 'No supported photos or videos found.' : '',
        skipped ? `Skipped ${skipped} hidden, empty or unsupported file${skipped === 1 ? '' : 's'}.` : '',
        unreadable ? `Could not read ${unreadable} file${unreadable === 1 ? '' : 's'} or folder${unreadable === 1 ? '' : 's'}.` : '',
      ].join(' ').trim());
    } catch {
      setFolderNotice('Could not read this folder. Try choosing the files directly.');
    } finally {
      setScanning(false);
    }
  };

  const handleFilesChange = (newFiles: File[]): void => {
    if (discarding || newFiles.length === 0) return;
    setFolderNotice('');
    void queueFiles(newFiles);
  };

  // A share from another app arrives once; queue it unless a batch is running.
  useEffect(() => {
    if (!sharedFiles?.length || batchStarted || acceptedSharedFilesRef.current === sharedFiles) return;
    acceptedSharedFilesRef.current = sharedFiles;
    void queueFiles(sharedFiles);
    setOpen(true);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- only a new share should reopen the dialog
  }, [sharedFiles]);

  const resetForm = (): void => {
    setFolderNotice('');
    uploadBatchRef.current = null;
    updateQueue(() => []);
    setBatchStarted(false);
    setCharacterId(resolvedDefaultCharacterId === null ? '' : String(resolvedDefaultCharacterId));
    setAudience('everyone');
    setAudienceUserIds([]);
    setDiscoverable(true);
    setAnnounce(true);
    setUploadInterestIds(lastInterestIds);
    setProgress(0);
  };

  const discardBatch = async (): Promise<void> => {
    setDiscarding(true);
    try {
      for (const item of pending) {
        if (item.reservation !== null) await discardUploadReservation(item.reservation);
      }
      resetForm();
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not clear unfinished uploads. Try again.');
    } finally {
      onUploaded();
      setDiscarding(false);
    }
  };

  const removeItem = async (id: number): Promise<void> => {
    const item = pending.find((candidate) => candidate.id === id);
    if (!item || item.status === 'completed') return;
    setDiscarding(true);
    try {
      if (item.reservation !== null) await discardUploadReservation(item.reservation);
      updateQueue((items) => items.filter((candidate) => candidate.id !== id));
      if (pending.length === 1) setBatchStarted(false);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not clear this unfinished upload. Try again.');
    } finally {
      onUploaded();
      setDiscarding(false);
    }
  };

  const upload = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
    event.preventDefault();
    if (uploading || discarding || selecting || unchecked > 0 || uploadAbortRef.current !== null) return;
    if (isEvent && !hasEvent) { toast.error('Choose an available event before uploading.'); return; }
    if (pending.length === 0) { toast.error('Choose at least one file to upload.'); return; }
    if (completed === pending.length) {
      if (doneHref) { window.location.assign(doneHref); return; }
      if (!isPage) setOpen(false);
      resetForm();
      return;
    }

    const destination: MediaUploadDestination = isEvent ? { kind: 'event', ulid: selectedEventUlid }
      : isLibrary ? { kind: 'library', collectionUlid: libraryCollectionUlid ?? null }
        : { kind: 'gallery', characterId: characterId === '' ? null : Number(characterId), audience, audienceUserIds,
          discoverable: discoverable && !(characterId === '' && onlyMe), announce: announce && !onlyMe, interestIds: uploadInterestIds,
          uploadBatch: uploadBatchRef.current ??= newUploadBatchId() };
    const controller = new AbortController();
    uploadAbortRef.current = controller;
    setUploading(true);
    setBatchStarted(true);
    let totalCompleted = completed;
    let lastError = '';
    let canceled = false;
    try {
      for (let index = 0; index < selectionRef.current.length; index += 1) {
        // A drop can append files while an earlier upload is in flight.
        if (selectionRef.current[index]!.check?.destination !== checkUrl) await checkNext();
        const item = selectionRef.current[index]!;
        if (item.status === 'completed' || skipped(item)) continue;
        if (controller.signal.aborted) { canceled = true; break; }
        updateItem(item.id, { status: 'preparing', progress: 0, error: null });
        try {
          await uploadMediaFile({ file: item.file, checkedHash: item.check?.hash, liveClip: item.liveClip ?? null, title: item.title, destination, signal: controller.signal, reservation: item.reservation,
            onProgress: (phase, percent) => {
              updateItem(item.id, { status: phase, progress: percent });
              setProgress(percent);
            },
          });
          totalCompleted += 1;
          updateItem(item.id, { status: 'completed', progress: 100, error: null, reservation: null });
        } catch (error) {
          // A concurrent upload can finish between selection and reservation.
          if (error instanceof UploadAttemptError && error.duplicate) {
            updateItem(item.id, {
              status: 'queued', reservation: null, progress: 0,
              check: { destination: checkUrl, hash: item.check?.hash ?? null, result: 'duplicate' },
            });
            continue;
          }
          canceled = error instanceof UploadAttemptError ? error.canceled : error instanceof DOMException && error.name === 'AbortError';
          lastError = error instanceof Error ? error.message : 'Upload failed.';
          updateItem(item.id, { status: canceled ? 'canceled' : 'failed', error: canceled ? null : lastError,
            reservation: error instanceof UploadAttemptError ? error.reservation : null });
          if (canceled || controller.signal.aborted) { canceled = true; break; }
        }
      }
      if (canceled) {
        for (const item of selectionRef.current) {
          if (item.reservation === null) continue;
          try {
            await discardUploadReservation(item.reservation);
            updateItem(item.id, { status: 'canceled', reservation: null });
          } catch {
            updateItem(item.id, { error: 'Could not clear this unfinished upload. Choose different files to retry cleanup.' });
          }
        }
      }
      onUploaded();
      const total = selectionRef.current.filter((item) => !skipped(item)).length;
      if (total === 0) {
        setBatchStarted(false);
        uploadBatchRef.current = null;
        return;
      }
      if (canceled) {
        toast.info(totalCompleted > 0 ? `${totalCompleted} upload${totalCompleted === 1 ? '' : 's'} completed before cancellation.` : 'Upload canceled.');
      } else if (totalCompleted === total) {
        toast.success(isEvent
          ? 'Upload complete. Each item shows its sharing and processing status.'
          : skipReview
            ? (total === 1 ? 'Upload complete.' : 'Uploads complete.')
            : total === 1 ? 'Upload complete. It will be reviewed before others can see it.' : 'Uploads complete. They will be reviewed before others can see them.');
      } else {
        toast.error(total === 1 ? lastError : `${totalCompleted} of ${total} uploaded. Retry failed files below.`);
      }
    } finally {
      setUploading(false);
      uploadAbortRef.current = null;
    }
  };

  if (uploadRestriction) {
    return <RestrictionNotice restriction={uploadRestriction} />;
  }

  const personaPrivacy = uploadPersona
    ? `${uploadPersona.display_name}'s privacy setting applies: ${uploadPersona.audience === 'specific' ? (uploadPersona.audience_user_ids.length === 0 ? 'Only me' : 'Specific people') : PERSONA_AUDIENCE_LABELS[uploadPersona.audience]}. Change it on ${uploadPersona.display_name}'s profile.`
    : null;

  const filesSection = <>
    <FileDropzone
      accept="image/*,video/*,.heic,.heif"
      files={pending.map((item) => item.file)}
      label={pending.length > 0 ? 'Add more photos or videos' : 'Drop photos, videos or folders here'}
      multiple
      onFilesChange={handleFilesChange}
      onFolders={(selection) => void addFolders(selection)}
      disabled={discarding || scanning}
      browseLabel={pending.length > 0 ? 'Add more files' : 'Browse files'}
      helperText="Includes photos and videos in subfolders. Folder names stay on this device."
    />
    {selecting && <p role="status" className="text-sm">{scanning ? 'Reading folders…' : 'Checking for Live Photos…'}</p>}
    {unchecked > 0 && <p aria-live="polite" className="text-sm text-muted-foreground">
      {checkUrl ? 'Checking for duplicates' : 'Reading files'}… {unchecked} remaining
    </p>}
    {unverified && <p role="status" className="text-sm text-muted-foreground">Some files couldn’t be checked in advance. They’ll stay in the queue.</p>}
    {skippedCount > 0 && <p role="status" className="rounded-md bg-muted px-3 py-2 text-sm">
      {skippedCount} {skippedCount === 1 ? 'file is' : 'files are'} already {isEvent ? 'shared here' : isLibrary ? 'in your Library' : 'uploaded'} and {skippedCount === 1 ? 'was' : 'were'} skipped.
    </p>}
    {folderNotice && <p role="status" className="text-sm text-muted-foreground">{folderNotice}</p>}
    {!isPage && <p className="text-sm text-muted-foreground">If iCloud photo selection is slow, choose 1–2 photos at a time and add more while uploads run. Your device may need to download photos before returning here. Vora keeps the original files your device supplies; previews are separate.</p>}
    {isEvent && <div className="grid gap-2 rounded-md border p-3">
      {eventOptions !== undefined ? <label className="grid gap-1 text-sm">Destination event
        <select value={hasEvent ? selectedEventUlid : ''} onChange={(event) => setSelectedEventUlid(event.target.value)} disabled={locked || eventOptions.length === 0}
          className="w-full rounded-md border border-input bg-background px-3 py-2">
          <option value="">Choose an event</option>
          {eventOptions.map((option) => <option key={option.ulid} value={option.ulid}>{option.name}</option>)}
        </select>
      </label> : <p className="text-sm font-medium">Destination: this event</p>}
      {selectedEvent ? <p className="text-sm text-muted-foreground">{selectedEvent.name}: {selectedEvent.visibility === 'specific' ? 'Only selected attendees can view uploads.' : 'All approved attendees can view uploads.'}</p>
        : eventOptions?.length === 0 ? <p className="text-sm text-muted-foreground">No events are available for uploads. Ask an administrator to add an event or grant access.</p>
          : !hasEvent && <p className="text-sm text-muted-foreground">{selectedEventUlid ? 'The selected event is no longer available. Choose another event.' : 'Choose where these photos and videos belong.'}</p>}
    </div>}
    {pending.length > 0 && <>
      <p role="status" className="text-sm">{completed} of {pending.length} uploaded</p>
      <UploadQueue items={pending} locked={locked} busy={uploading || discarding || selecting} onRemove={(id) => void removeItem(id)} onTitleChange={(id, title) => updateItem(id, { title })} />
    </>}
  </>;

  const sharingSection = <>
    {isEvent ? (
      <p className="text-sm text-muted-foreground">{eventUploadsRequireReview ? 'Uploads are shared with people who can access this event after review.' : 'Your account can publish completed Event uploads without review. Each item shows its current status.'} Event access controls who can view them.</p>
    ) : isLibrary ? (
      <p className="text-sm text-muted-foreground">
        {libraryShared ? `This collection is shared. Its recipients can view and save new uploads${skipReview ? '' : ' after review'}.` : 'Only you can see these uploads in your private Library.'}
      </p>
    ) : characterId === '' ? (
      <AudienceField
        audience={audience}
        onAudienceChange={setAudience}
        selectedUserIds={audienceUserIds}
        onSelectedUserIdsChange={setAudienceUserIds}
        disabled={locked}
        specificRelationship="mutuals"
        offerOnlyMe
      />
    ) : null}
    {!isLibrary && !isEvent && <>
      {!onlyMe && <fieldset className="grid gap-3">
        <legend className="mb-1 text-sm font-medium">Where it shows up</legend>
        <div className="grid gap-0.5 text-sm">
          <label className="flex items-center gap-2">
            <input
              type="checkbox"
              checked={announce}
              onChange={(event) => setAnnounce(event.target.checked)}
              disabled={locked}
              aria-describedby="upload-feed-help"
            />
            Post to the feed
          </label>
          <p id="upload-feed-help" className="pl-6 text-muted-foreground">
            Adds a feed post and notifies {ownerPossessive} followers who can see it. This doesn&apos;t change who can see it.
          </p>
        </div>
        {characterId === '' && <div className="grid gap-0.5 text-sm">
          <label className="flex items-center gap-2">
            <input
              type="checkbox"
              checked={discoverable}
              onChange={(event) => setDiscoverable(event.target.checked)}
              disabled={locked}
              aria-describedby="upload-explore-help"
            />
            Show in Explore
          </label>
          <p id="upload-explore-help" className="pl-6 text-muted-foreground">Otherwise people find it on your profile or by direct link.</p>
        </div>}
      </fieldset>}
      <div className="grid gap-1">
        <span className="text-sm">Interests</span>
        <InterestPicker value={uploadInterestIds} onChange={setUploadInterestIds} disabled={locked} />
      </div>
      <p className="rounded-md border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-950 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100">{sharingSummary}</p>
    </>}
  </>;

  const actionsSection = <>
    <div className="flex flex-wrap items-center gap-3">
      <Button type="submit" disabled={uploading || discarding || selecting || unchecked > 0 || (isEvent && !hasEvent) || pending.length === 0}>
        {uploading ? 'Uploading…' : batchStarted ? (completed === pending.length ? 'Done' : pending.some((item) => item.status === 'queued' || item.status === 'canceled') ? 'Continue unfinished' : 'Retry failed') : 'Upload'}
      </Button>
      {!batchStarted && pending.length + skippedCount > 0 && <Button type="button" variant="outline" disabled={discarding || selecting} onClick={() => { setFolderNotice(''); updateQueue(() => []); }}>Clear selected files</Button>}
      {batchStarted && !uploading && <Button type="button" variant="outline" disabled={discarding || selecting} onClick={() => void discardBatch()}>{discarding ? 'Clearing…' : 'Choose different files'}</Button>}
    </div>
    {uploading && (
      <UploadProgress
        label={uploadLabel}
        progress={progress}
        onCancel={() => uploadAbortRef.current?.abort()}
      />
    )}
  </>;

  if (isPage) {
    const allDone = batchStarted && pending.length > 0 && completed === pending.length;
    return (
      <form onSubmit={(event) => void upload(event)} className="flex flex-wrap items-start gap-6">
        <div className="grid min-w-0 flex-[999_1_32rem] gap-4">
          {filesSection}
          <details className="rounded-md border border-border bg-card px-3 py-2 text-sm text-muted-foreground">
            <summary className="cursor-pointer text-foreground">Tips for large batches and iCloud photos</summary>
            <div className="mt-2 grid gap-2">
              <p>HEIC/HEIF originals are kept with JPEG previews. To keep Live Photos, export them from Photos on a Mac with File → Export → Export Unmodified Original, then add each photo and its .MOV together.</p>
              <p className="text-sm text-muted-foreground">If iCloud photo selection is slow, choose 1–2 photos at a time and add more while uploads run. Your device may need to download photos before returning here. Vora keeps the original files your device supplies; previews are separate.</p>
              <p className="text-xs text-muted-foreground">{screenAwake ? 'Your screen stays on while this window is open. Stay on this page until uploads finish.' : 'Keep this page open and your device awake until uploads finish.'} Use Continue unfinished or Retry failed to retry this queue without adding the same files again. After reloading the page, choose the same files and destination: videos may resume uploaded parts. Photos and some videos restart. Uploaded files are kept when you retry.</p>
            </div>
          </details>
        </div>
        <section aria-label="Sharing" className="grid min-w-0 flex-[1_1_22rem] gap-4 rounded-lg border border-border bg-card p-4">
          {!isEvent && !isLibrary && <UploadIdentityChips disabled={locked} />}
          {personaPrivacy !== null && <p className="rounded-md bg-muted px-3 py-2 text-sm">{personaPrivacy}</p>}
          {sharingSection}
          {actionsSection}
          {allDone && !isEvent && !isLibrary && <p className="text-sm"><a href="/me" className="font-medium underline underline-offset-4">See your uploads on your profile</a></p>}
        </section>
      </form>
    );
  }

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!uploading && !discarding) setOpen(next); }}>
      <DialogTrigger asChild>
        <Button size={triggerSize} variant={triggerVariant}>{triggerLabel}</Button>
      </DialogTrigger>
      <DialogContent className="max-h-[90dvh] min-w-0 grid-cols-1 overflow-y-auto">
        <DialogHeader>
          <DialogTitle>Upload media</DialogTitle>
        </DialogHeader>
        <form onSubmit={(event) => void upload(event)} className="grid min-w-0 grid-cols-1 gap-4">
          {filesSection}
          {!isEvent && !isLibrary && uploaderName !== null && (
            <p className="rounded-md bg-muted px-3 py-2 text-sm">
              <span className="font-medium">Uploading as {uploaderName}.</span>{' '}
              {personaPrivacy ?? "The persona's privacy setting applies."}
            </p>
          )}
          {sharingSection}
          <p className="text-xs text-muted-foreground">{screenAwake ? 'Your screen stays on while this window is open. Stay on this page until uploads finish.' : 'Keep this page open and your device awake until uploads finish.'} Use Continue unfinished or Retry failed to retry this queue without adding the same files again. After reloading the page, choose the same files and destination: videos may resume uploaded parts. Photos and some videos restart. Uploaded files are kept when you retry.</p>
          {actionsSection}
        </form>
      </DialogContent>
    </Dialog>
  );
}
