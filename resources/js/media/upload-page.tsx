import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { eventFormReturnPath } from '@/events/links';
import { takeSharedFiles } from '@/events/sharedFiles';
import { readInitialData } from '@/initialData';
import { instanceProfile } from '@/instance';
import { libraryReturnPath } from '@/library/links';
import { MediaUploader, type ProfileUploadContext } from '@/media/MediaUploader';
import { type ProfileSetupData, ProfileSetupStep } from '@/media/ProfileSetupStep';
import { destinationUrl, type MediaUploadDestination, type UploadCollectionOption, type UploadEventOption } from '@/media/uploadDestination';

interface UploadBootstrap {
  upload?: {
    destination: MediaUploadDestination;
    profile: ProfileUploadContext | null;
    events: UploadEventOption[] | null;
    event_uploads_require_review: boolean;
    collections: UploadCollectionOption[] | null;
  };
  profileSetup?: ProfileSetupData | null;
}

/** Where "Back" goes for a destination: the page the viewer came from when it fits, else the destination's home. */
function backLink(destination: MediaUploadDestination, from: string | null, libraryName: string): { href: string; label: string } {
  switch (destination.kind) {
    case 'profile': return { href: '/me', label: 'your profile' };
    case 'event': return { href: eventFormReturnPath(from, '', window.location.origin), label: 'Events' };
    case 'library':
    case 'collection': return { href: libraryReturnPath(from, '', window.location.origin), label: libraryName };
  }
}

function heading(destination: MediaUploadDestination, collections: UploadCollectionOption[] | null, libraryName: string): string {
  switch (destination.kind) {
    case 'profile': return 'Upload photos & videos';
    case 'event': return 'Add photos & videos to an event';
    case 'library': return `Upload to ${libraryName}`;
    case 'collection': return `Upload to ${collections?.find((collection) => collection.ulid === destination.ulid)?.name ?? libraryName}`;
  }
}

export function MediaUploadPage() {
  const { upload, profileSetup } = readInitialData<UploadBootstrap>();
  const [setup, setSetup] = useState(profileSetup ?? null);
  const [destination, setDestination] = useState(upload?.destination);
  const [sharedFiles, setSharedFiles] = useState<File[]>();
  const from = new URLSearchParams(window.location.search).get('from');
  const libraryName = instanceProfile() === 'event' ? 'My collection' : 'Library';

  // A share from another app (public/sw.js) arrives once, flagged in the URL.
  useEffect(() => {
    const url = new URL(window.location.href);
    if (url.searchParams.get('shared') !== '1') return;
    url.searchParams.delete('shared');
    window.history.replaceState(window.history.state, '', url);
    void takeSharedFiles().then(setSharedFiles).catch(() => toast.error('Could not open the shared files. Choose them below.'));
  }, []);

  if (!upload || !destination) {
    return <p role="alert">Could not load the upload destination. Reload this page to try again.</p>;
  }

  const back = backLink(destination, from, libraryName);
  const changeDestination = (next: MediaUploadDestination): void => {
    setDestination(next);
    // A reload opens on the same destination.
    window.history.replaceState(window.history.state, '', destinationUrl(next, window.location.href));
  };

  return (
    <div className={`${BROWSING_PAGE_WIDTH} px-4 py-6`}>
      <a href={back.href} className="text-sm text-muted-foreground hover:text-foreground">&larr; Back to {back.label}</a>
      <h1 className="mt-2 break-words text-2xl font-bold">{heading(destination, upload.collections, libraryName)}</h1>
      <p className="mb-6 text-muted-foreground">Add files or folders to one queue. You can keep adding files while uploads run.</p>
      {/* Asked before a first profile upload, when the page opens on the profile. It
          replaces the uploader, so it is never shown once files may be queued. */}
      {setup && upload.destination.kind === 'profile' ? (
        <ProfileSetupStep setup={setup} onDone={() => setSetup(null)} />
      ) : (
        <MediaUploader
          destination={destination}
          onDestinationChange={changeDestination}
          profile={upload.profile}
          events={upload.events}
          eventUploadsRequireReview={upload.event_uploads_require_review}
          collections={upload.collections}
          libraryName={libraryName}
          sharedFiles={sharedFiles}
          doneHref={destination.kind === 'profile' ? undefined : back.href}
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
