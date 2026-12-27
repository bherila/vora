import { type FormEvent, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { AudienceField } from '@/community/AudienceField';
import { InterestPicker } from '@/components/interest-picker';
import { FileDropzone } from '@/components/media/FileDropzone';
import { UploadProgress } from '@/components/media/UploadProgress';
import { RestrictionNotice } from '@/components/restriction-notice';
import { Button } from '@/components/ui/button';
import { useActiveIdentityId } from '@/identity';
import { libraryTerms } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { audienceReaders, profileSharingText } from '@/media/audienceText';
import { normalizeMediaFile } from '@/media/fileTypes';
import type { FolderSelection } from '@/media/folderSelection';
import { isClipCandidate, isStillCandidate, type LivePhotoPair, pairLivePhotos } from '@/media/livePhoto';
import { type Audience } from '@/media/types';
import { type MediaUploadDestination, type ProfileUploadContext, type UploadCollectionOption, type UploadEventOption } from '@/media/uploadDestination';
import { UploadDestinationPicker } from '@/media/UploadDestinationPicker';
import { UploadIdentityChips } from '@/media/UploadIdentityChips';
import { discardUploadReservation, UploadAttemptError, uploadMediaFile, type UploadTarget } from '@/media/uploadMediaFile';
import { type QueuedUpload, UploadQueue } from '@/media/UploadQueue';
import { uploadsSkipReview } from '@/media/uploadReview';
import { useScreenWakeLock } from '@/media/useScreenWakeLock';
import { useUploadQueue } from '@/media/useUploadQueue';
import { activeRestriction } from '@/restrictions';

/** A fresh batch id; null where the browser cannot make one (grouping then falls back to time). */
function newUploadBatchId(): string | null {
  return typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : null;
}

const PERSONA_AUDIENCE_LABELS: Record<Exclude<Audience, 'specific'>, string> = {
  everyone: t('Everyone'),
  followers: t('Followers'),
  mutuals: t('Mutuals'),
};

/** Where a selection's hashes are checked: null until an Event or collection is chosen. */
function duplicateCheckUrl(destination: MediaUploadDestination, chosen: boolean, eventUlid: string | undefined): string | null {
  if (!chosen) return null;
  switch (destination.kind) {
    case 'profile': return '/api/media/upload-duplicates';
    case 'library':
    case 'collection': return '/api/library/upload-duplicates';
    case 'event': return `/api/events/${encodeURIComponent(eventUlid ?? '')}/upload-duplicates`;
  }
}

function skippedText(kind: MediaUploadDestination['kind'], count: number): string {
  switch (kind) {
    case 'profile': return tc(':count file is already uploaded and was skipped.|:count files are already uploaded and were skipped.', count);
    case 'event': return tc(':count file is already shared here and was skipped.|:count files are already shared here and were skipped.', count);
    case 'library':
    case 'collection': return tc(':count file is already in :library and was skipped.|:count files are already in :library and were skipped.', count, { library: libraryTerms().yours });
  }
}

function defaultTitleForFile(file: File): string {
  const lastDot = file.name.lastIndexOf('.');
  return lastDot > 0 ? file.name.slice(0, lastDot) : file.name;
}

interface MediaUploaderProps {
  destination: MediaUploadDestination;
  onDestinationChange: (destination: MediaUploadDestination) => void;
  /** Null where the profile is not a destination. */
  profile: ProfileUploadContext | null;
  /** Events the viewer can upload to; null where Events are off. */
  events: UploadEventOption[] | null;
  eventUploadsRequireReview: boolean;
  /** The viewer's own collections; null without Library storage. */
  collections: UploadCollectionOption[] | null;
  /** Files shared to the app from another app; queued once each. */
  sharedFiles?: File[] | undefined;
  /** Where Done goes once a batch has finished; without it Done starts a new batch. */
  doneHref?: string | undefined;
}

/**
 * Legacy direct uploader used by the upload regression tests. UploadGrid
 * handles /upload with private drafts and Submit. Profile uploads here are
 * made *on* a profile (the account or one of its personas) and choose their
 * audience; Event and Library uploads take their access from the destination.
 * Duplicate checks follow the destination, so changing it before the batch
 * starts checks the queue again; once a batch starts the destination is fixed.
 */
export function MediaUploader({
  destination,
  onDestinationChange,
  profile,
  events,
  eventUploadsRequireReview,
  collections,
  sharedFiles,
  doneHref,
}: MediaUploaderProps) {
  const uploadRestriction = activeRestriction('media.upload');
  const activeIdentityId = useActiveIdentityId();
  const characters = profile?.characters ?? [];
  const lastInterestIds = profile?.last_interest_ids ?? [];
  const resolvedDefaultCharacterId = destination.kind === 'profile' ? activeIdentityId : null;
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
  // Held while the page is open: picking (iCloud downloads) and uploading.
  const screenAwake = useScreenWakeLock(true) === 'held';
  const [progress, setProgress] = useState(0);
  const selectedEvent = destination.kind === 'event' ? events?.find((option) => option.ulid === destination.ulid) : undefined;
  const selectedCollection = destination.kind === 'collection' ? collections?.find((option) => option.ulid === destination.ulid) : undefined;
  // Opened on Events or the Library with nothing selected, the viewer must choose first.
  const hasDestination = destination.kind === 'event' ? selectedEvent !== undefined
    : destination.kind === 'collection' ? selectedCollection !== undefined : true;
  const checkUrl = duplicateCheckUrl(destination, hasDestination, selectedEvent?.ulid);
  const { pending, selectionRef, updateQueue, updateItem, checkNext, skipped, skippedCount, unchecked, unverified } = useUploadQueue(checkUrl);
  const locked = uploading || discarding || batchStarted;
  const selecting = scanning || pairing > 0;
  const completed = pending.filter((item) => item.status === 'completed').length;
  const activeIndex = pending.findIndex((item) => item.status === 'preparing' || item.status === 'uploading');
  const activeItem = pending[activeIndex];
  const uploadLabel = activeItem ? activeItem.status === 'preparing'
    ? t('Preparing :index of :total: :name', { index: activeIndex + 1, total: pending.length, name: activeItem.file.name })
    : t('Uploading :index of :total: :name', { index: activeIndex + 1, total: pending.length, name: activeItem.file.name }) : t('Uploading…');
  const uploadAbortRef = useRef<AbortController | null>(null);
  // Profile uploads go to the navbar's active identity, chosen with Post as;
  // a persona's own privacy setting then applies.
  const uploadPersona = characterId === '' ? undefined : characters.find((character) => String(character.id) === characterId);
  const uploaderName = characterId === '' ? null : uploadPersona?.display_name ?? t('a persona');
  const privacyKnown = characterId === '' || uploadPersona !== undefined;
  const effectiveAudience = uploadPersona?.audience ?? audience;
  const effectiveAudienceUserIds = uploadPersona?.audience_user_ids ?? audienceUserIds;
  const onlyMe = privacyKnown && effectiveAudience === 'specific' && effectiveAudienceUserIds.length === 0;
  const plural = pending.length > 1;
  const skipReview = uploadsSkipReview();
  const sharingSummary = onlyMe
    ? plural ? t('Only you can see these uploads. Nothing is posted to the feed.') : t('Only you can see this upload. Nothing is posted to the feed.')
    : [
      profileSharingText({
        readers: privacyKnown ? audienceReaders(effectiveAudience, effectiveAudienceUserIds.length, uploaderName) : t('people allowed by its privacy setting'),
        count: plural ? pending.length : 1, persona: uploaderName, skipReview,
      }),
      announce ? plural ? t('They are also posted to the feed.') : t('It is also posted to the feed.') : plural ? t('They are not posted to the feed.') : t('It is not posted to the feed.'),
      ...(characterId === '' ? [discoverable ? plural ? t('They are listed in Explore.') : t('It is listed in Explore.') : plural ? t('They are not listed in Explore.') : t('It is not listed in Explore.')] : []),
    ].join(' ');

  // Follow the active identity (and the destination) until a batch starts.
  useEffect(() => {
    if (!batchStarted) setCharacterId(resolvedDefaultCharacterId === null ? '' : String(resolvedDefaultCharacterId));
  }, [resolvedDefaultCharacterId, batchStarted]);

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
          id: nextIdRef.current++, file: normalizeMediaFile(file), title: defaultTitleForFile(file), status: 'queued', progress: 0, error: null, reservation: null,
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
        files.length === 0 ? t('No supported photos or videos found.') : '',
        skipped ? tc('Skipped :count hidden, empty or unsupported file.|Skipped :count hidden, empty or unsupported files.', skipped) : '',
        unreadable ? tc('Could not read :count file or folder.|Could not read :count files or folders.', unreadable) : '',
      ].join(' ').trim());
    } catch {
      setFolderNotice(t('Could not read this folder. Try choosing the files directly.'));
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
    // eslint-disable-next-line react-hooks/exhaustive-deps -- only a new share should queue files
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
      toast.error(error instanceof Error ? error.message : t('Could not clear unfinished uploads. Try again.'));
    } finally {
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
      toast.error(error instanceof Error ? error.message : t('Could not clear this unfinished upload. Try again.'));
    } finally {
      setDiscarding(false);
    }
  };

  const upload = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
    event.preventDefault();
    if (uploading || discarding || selecting || unchecked > 0 || uploadAbortRef.current !== null) return;
    if (!hasDestination) { toast.error(destination.kind === 'collection' ? t('Choose a collection before uploading.') : t('Choose an available event before uploading.')); return; }
    if (pending.length === 0) { toast.error(t('Choose at least one file to upload.')); return; }
    if (completed === pending.length) {
      if (doneHref) { window.location.assign(doneHref); return; }
      resetForm();
      return;
    }

    const target: UploadTarget = destination.kind === 'event' ? { kind: 'event', ulid: selectedEvent?.ulid ?? '' }
      : destination.kind === 'collection' || destination.kind === 'library' ? { kind: 'library', collectionUlid: selectedCollection?.ulid ?? null }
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
          await uploadMediaFile({ file: item.file, checkedHash: item.check?.hash, liveClip: item.liveClip ?? null, title: item.title, destination: target, signal: controller.signal, reservation: item.reservation,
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
          lastError = error instanceof Error ? error.message : t('Upload failed.');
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
            updateItem(item.id, { error: t('Could not clear this unfinished upload. Choose different files to retry cleanup.') });
          }
        }
      }
      const total = selectionRef.current.filter((item) => !skipped(item)).length;
      if (total === 0) {
        setBatchStarted(false);
        uploadBatchRef.current = null;
        return;
      }
      if (canceled) {
        toast.info(totalCompleted > 0 ? tc(':count upload completed before cancellation.|:count uploads completed before cancellation.', totalCompleted) : t('Upload canceled.'));
      } else if (totalCompleted === total) {
        toast.success(destination.kind === 'event'
          ? t('Upload complete. Each item shows its sharing and processing status.')
          : skipReview
            ? (tc('Upload complete.|Uploads complete.', total))
            : tc('Upload complete. It will be reviewed before others can see it.|Uploads complete. They will be reviewed before others can see them.', total));
      } else {
        toast.error(total === 1 ? lastError : tc(':total_completed of :count uploaded. Retry failed files below.', total, { total_completed: totalCompleted }));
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
    ? t(':name\'s privacy setting applies: :value. Change it on :name\'s profile.', { name: uploadPersona.display_name, value: uploadPersona.audience === 'specific' ? (uploadPersona.audience_user_ids.length === 0 ? t('Only me') : t('Specific people')) : PERSONA_AUDIENCE_LABELS[uploadPersona.audience] })
    : null;

  const filesSection = <>
    <FileDropzone
      accept="image/*,video/*,.heic,.heif"
      files={pending.map((item) => item.file)}
      label={pending.length > 0 ? t('Add more photos or videos') : t('Drop photos, videos or folders here')}
      multiple
      onFilesChange={handleFilesChange}
      onFolders={(selection) => void addFolders(selection)}
      disabled={discarding || scanning}
      browseLabel={pending.length > 0 ? t('Add more files') : t('Browse files')}
      helperText={t('Includes photos and videos in subfolders. Folder names stay on this device.')}
    />
    {selecting && <p role="status" className="text-sm">{scanning ? t('Reading folders…') : t('Checking for Live Photos…')}</p>}
    {unchecked > 0 && <p aria-live="polite" className="text-sm text-muted-foreground">
      {checkUrl ? tc('Checking for duplicates… :count remaining', unchecked) : tc('Reading files… :count remaining', unchecked)}
    </p>}
    {unverified && <p role="status" className="text-sm text-muted-foreground">{t('Some files couldn’t be checked in advance. They’ll stay in the queue.')}</p>}
    {skippedCount > 0 && <p role="status" className="rounded-md bg-muted px-3 py-2 text-sm">
      {skippedText(destination.kind, skippedCount)}
    </p>}
    {folderNotice && <p role="status" className="text-sm text-muted-foreground">{folderNotice}</p>}
    {pending.length > 0 && <>
      <p role="status" className="text-sm">{tc(':completed of :count uploaded', pending.length, { completed })}</p>
      <UploadQueue items={pending} locked={locked} busy={uploading || discarding || selecting} onRemove={(id) => void removeItem(id)} onTitleChange={(id, title) => updateItem(id, { title })} />
    </>}
  </>;

  const sharingSection = <>
    {destination.kind === 'event' ? (
      <p className="text-sm text-muted-foreground">{eventUploadsRequireReview ? t('Uploads are shared with people who can access this event after review.') : t('Your account can publish completed Event uploads without review. Each item shows its current status.')}{' '}{t('Event access controls who can view them.')}</p>
    ) : destination.kind === 'collection' && !selectedCollection ? (
      <p className="text-sm text-muted-foreground">{t('Choose one of your collections, or “:unfiled”.', { unfiled: libraryTerms().unfiled })}</p>
    ) : destination.kind === 'collection' || destination.kind === 'library' ? (
      <p className="text-sm text-muted-foreground">
        {selectedCollection?.shared ? skipReview ? t('This collection is shared. Its recipients can view and save new uploads.') : t('This collection is shared. Its recipients can view and save new uploads after review.') : t('Only you can see these uploads in :yours.', { yours: libraryTerms().yours })}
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
    {destination.kind === 'profile' && <>
      {!onlyMe && <fieldset className="grid gap-3">
        <legend className="mb-1 text-sm font-medium">{t('Where it shows up')}</legend>
        <div className="grid gap-0.5 text-sm">
          <label className="flex items-center gap-2">
            <input
              type="checkbox"
              checked={announce}
              onChange={(event) => setAnnounce(event.target.checked)}
              disabled={locked}
              aria-describedby="upload-feed-help"
            />
            {t('Post to the feed')}
          </label>
          <p id="upload-feed-help" className="pl-6 text-muted-foreground">
            {uploaderName === null ? t('Adds a feed post and notifies your followers who can see it. This doesn\'t change who can see it.') : t('Adds a feed post and notifies :name\'s followers who can see it. This doesn\'t change who can see it.', { name: uploaderName })}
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
            {t('Show in Explore')}
          </label>
          <p id="upload-explore-help" className="pl-6 text-muted-foreground">{t('Otherwise people find it on your profile or by direct link.')}</p>
        </div>}
      </fieldset>}
      <div className="grid gap-1">
        <span className="text-sm">{t('Interests')}</span>
        <InterestPicker value={uploadInterestIds} onChange={setUploadInterestIds} disabled={locked} />
      </div>
      <p className="rounded-md border border-blue-200 bg-blue-50 px-3 py-2 text-sm text-blue-950 dark:border-blue-900 dark:bg-blue-950/40 dark:text-blue-100">{sharingSummary}</p>
    </>}
  </>;

  const actionsSection = <>
    <div className="flex flex-wrap items-center gap-3">
      <Button type="submit" disabled={uploading || discarding || selecting || unchecked > 0 || !hasDestination || pending.length === 0}>
        {uploading ? t('Uploading…') : batchStarted ? (completed === pending.length ? t('Done') : pending.some((item) => item.status === 'queued' || item.status === 'canceled') ? t('Continue unfinished') : t('Retry failed')) : t('Upload')}
      </Button>
      {!batchStarted && pending.length + skippedCount > 0 && <Button type="button" variant="outline" disabled={discarding || selecting} onClick={() => { setFolderNotice(''); updateQueue(() => []); }}>{t('Clear selected files')}</Button>}
      {batchStarted && !uploading && <Button type="button" variant="outline" disabled={discarding || selecting} onClick={() => void discardBatch()}>{discarding ? t('Clearing…') : t('Choose different files')}</Button>}
    </div>
    {uploading && (
      <UploadProgress
        label={uploadLabel}
        progress={progress}
        onCancel={() => uploadAbortRef.current?.abort()}
      />
    )}
  </>;

  const allDone = batchStarted && pending.length > 0 && completed === pending.length;
  return (
    <form onSubmit={(event) => void upload(event)} className="flex flex-wrap items-start gap-6">
      <div className="grid min-w-0 flex-[999_1_32rem] gap-4">
        {filesSection}
        <details className="rounded-md border border-border bg-card px-3 py-2 text-sm text-muted-foreground">
          <summary className="cursor-pointer text-foreground">{t('Tips for large batches and iCloud photos')}</summary>
          <div className="mt-2 grid gap-2">
            <p>{t('HEIC/HEIF originals are kept with JPEG previews. To keep Live Photos, export them from Photos on a Mac with File → Export → Export Unmodified Original, then add each photo and its .MOV together.')}</p>
            <p className="text-sm text-muted-foreground">{t('If iCloud photo selection is slow, choose 1–2 photos at a time and add more while uploads run. Your device may need to download photos before returning here. Vora keeps the original files your device supplies; previews are separate.')}</p>
            <p className="text-xs text-muted-foreground">{screenAwake ? t('Your screen stays on while this window is open. Stay on this page until uploads finish.') : t('Keep this page open and your device awake until uploads finish.')}{' '}{t('Use Continue unfinished or Retry failed to retry this queue without adding the same files again. After reloading the page, choose the same files and destination: videos may resume uploaded parts. Photos and some videos restart. Uploaded files are kept when you retry.')}</p>
          </div>
        </details>
      </div>
      <section aria-label={t('Sharing')} className="grid min-w-0 flex-[1_1_22rem] gap-4 rounded-lg border border-border bg-card p-4">
        <div className="grid gap-1">
          <UploadDestinationPicker
            destination={destination}
            profile={profile !== null}
            events={events}
            collections={collections}
            disabled={locked}
            onChange={onDestinationChange}
          />
          {batchStarted && <p className="text-xs text-muted-foreground">{t('To change where these go, choose different files.')}</p>}
        </div>
        {destination.kind === 'event' && <p className="text-sm text-muted-foreground">
          {selectedEvent ? selectedEvent.visibility === 'specific' ? t(':name: Only selected attendees can view uploads.', { name: selectedEvent.name }) : t(':name: All approved attendees can view uploads.', { name: selectedEvent.name })
            : events?.length === 0 ? t('No events are available for uploads. Ask an administrator to add an event or grant access.')
              : t('Choose where these photos and videos belong.')}
        </p>}
        {destination.kind === 'profile' && <UploadIdentityChips disabled={locked} />}
        {personaPrivacy !== null && <p className="rounded-md bg-muted px-3 py-2 text-sm">{personaPrivacy}</p>}
        {sharingSection}
        {actionsSection}
        {allDone && destination.kind === 'profile' && <p className="text-sm"><a href="/me" className="font-medium underline underline-offset-4">{t('See your uploads on your profile')}</a></p>}
      </section>
    </form>
  );
}
