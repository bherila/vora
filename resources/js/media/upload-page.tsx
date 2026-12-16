import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { eventFormReturnPath } from '@/events/links';
import { takeSharedFiles } from '@/events/sharedFiles';
import { readInitialData } from '@/initialData';
import { instanceProfile } from '@/instance';
import { libraryReturnPath } from '@/library/links';
import { type CharacterOption, type EventUploadOption, MediaUploadDialog } from '@/media/MediaUploadDialog';
import { type ProfileSetupData, ProfileSetupStep } from '@/media/ProfileSetupStep';

interface UploadBootstrap {
  mediaUpload?: { characters: CharacterOption[]; last_interest_ids: number[] };
  profileSetup?: ProfileSetupData | null;
  eventUpload?: { events: EventUploadOption[]; uploads_require_review: boolean };
  libraryUpload?: { collection: { ulid: string; name: string } | null; shared: boolean };
}

export function MediaUploadPage() {
  const { mediaUpload, profileSetup, eventUpload, libraryUpload } = readInitialData<UploadBootstrap>();
  const [setup, setSetup] = useState(profileSetup ?? null);
  const [sharedFiles, setSharedFiles] = useState<File[]>();
  const params = new URLSearchParams(window.location.search);
  const from = params.get('from');
  const back = eventUpload ? eventFormReturnPath(from, '', window.location.origin)
    : libraryUpload ? libraryReturnPath(from, '', window.location.origin) : '/me';
  const libraryName = instanceProfile() === 'event' ? 'My collection' : 'Library';
  const backLabel = eventUpload ? 'Events' : libraryUpload ? libraryName : 'your profile';

  useEffect(() => {
    if (!eventUpload) return;
    const url = new URL(window.location.href);
    if (url.searchParams.get('shared') !== '1') return;
    url.searchParams.delete('shared');
    window.history.replaceState(window.history.state, '', url);
    void takeSharedFiles().then(setSharedFiles).catch(() => toast.error('Could not open the shared files. Choose them below.'));
  }, [eventUpload]);

  if (!mediaUpload && !eventUpload && !libraryUpload) {
    return <p role="alert">Could not load the upload destination. Reload this page to try again.</p>;
  }

  return (
    <div className={`${BROWSING_PAGE_WIDTH} px-4 py-6`}>
      <a href={back} className="text-sm text-muted-foreground hover:text-foreground">&larr; Back to {backLabel}</a>
      <h1 className="mt-2 break-words text-2xl font-bold">
        {eventUpload ? 'Add photos & videos to an event' : libraryUpload ? `Upload to ${libraryUpload.collection?.name ?? libraryName}` : 'Upload photos & videos'}
      </h1>
      <p className="mb-6 text-muted-foreground">Add files or folders to one queue. You can keep adding files while uploads run.</p>
      {setup ? (
        <ProfileSetupStep setup={setup} onDone={() => setSetup(null)} />
      ) : (
        <MediaUploadDialog
          presentation="page"
          characters={mediaUpload?.characters ?? []}
          lastInterestIds={mediaUpload?.last_interest_ids ?? []}
          eventOptions={eventUpload?.events}
          eventUlid={eventUpload ? params.get('event_ulid') ?? undefined : undefined}
          eventUploadsRequireReview={eventUpload?.uploads_require_review ?? true}
          sharedFiles={sharedFiles}
          {...(libraryUpload && { libraryCollectionUlid: libraryUpload.collection?.ulid ?? null, libraryShared: libraryUpload.shared })}
          {...(!mediaUpload && { doneHref: back })}
          onUploaded={() => undefined}
        />
      )}
      <Toaster position="top-right" richColors closeButton />
    </div>
  );
}

const mountEl = document.getElementById('media-upload');
if (mountEl) {
  createRoot(mountEl).render(<MediaUploadPage />);
}
