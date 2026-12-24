import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { ShareTarget } from '@/chat/ShareTarget';
import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { eventFormReturnPath } from '@/events/links';
import { takeSharedFiles } from '@/events/sharedFiles';
import { readInitialData } from '@/initialData';
import { libraryTerms, moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';
import { libraryReturnPath } from '@/library/links';
import { type ProfileSetupData, ProfileSetupStep } from '@/media/ProfileSetupStep';
import { destinationUrl, type MediaUploadDestination, type ProfileUploadContext, type UploadCollectionOption, type UploadEventOption } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';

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
    case 'profile': return { href: '/me', label: t('your profile') };
    case 'event': return { href: eventFormReturnPath(from, '', window.location.origin), label: t('Events') };
    case 'library':
    case 'collection': return { href: libraryReturnPath(from, '', window.location.origin), label: libraryName };
  }
}

function heading(destination: MediaUploadDestination, collections: UploadCollectionOption[] | null, libraryName: string): string {
  switch (destination.kind) {
    case 'profile': return t('Upload photos & videos');
    case 'event': return t('Add photos & videos to an event');
    case 'library': return t('Upload to :library_name', { library_name: libraryName });
    case 'collection': return t('Upload to :name', { name: collections?.find((collection) => collection.ulid === destination.ulid)?.name ?? libraryName });
  }
}

export function MediaUploadPage() {
  const { upload, profileSetup } = readInitialData<UploadBootstrap>();
  const [setup, setSetup] = useState(profileSetup ?? null);
  const [destination, setDestination] = useState(upload?.destination);
  const [offer, setOffer] = useState<File>();
  const [sharedFiles, setSharedFiles] = useState<File[]>();
  const from = new URLSearchParams(window.location.search).get('from');
  const libraryName = libraryTerms().name;

  // A share from another app (public/sw.js) arrives once, flagged in the URL.
  useEffect(() => {
    const url = new URL(window.location.href);
    if (url.searchParams.get('shared') !== '1') return;
    url.searchParams.delete('shared');
    window.history.replaceState(window.history.state, '', url);
    void takeSharedFiles().then((files) => {
      if (files.length === 1 && files[0] && moduleEnabled('chat')) setOffer(files[0]);
      else setSharedFiles(files);
    }).catch(() => toast.error(t('Could not open the shared files. Choose them below.')));
  }, []);

  if (!upload || !destination) {
    return <p role="alert">{t('Could not load the upload destination. Reload this page to try again.')}</p>;
  }

  if (offer) return <ShareTarget file={offer} onUpload={() => {
    setSharedFiles([offer]);
    setOffer(undefined);
  }} />;

  const back = backLink(destination, from, libraryName);
  const changeDestination = (next: MediaUploadDestination): void => {
    setDestination(next);
    // A reload opens on the same destination.
    window.history.replaceState(window.history.state, '', destinationUrl(next, window.location.href));
  };

  const title = heading(destination, upload.collections, libraryName);

  return (
    <div className={`${BROWSING_PAGE_WIDTH} px-4 py-6`}>
      {/* Asked before a first profile upload, when the page opens on the profile. It
          replaces the uploader, so it is never shown once files may be added. */}
      {setup && upload.destination.kind === 'profile' ? <>
        <a href={back.href} className="text-sm text-muted-foreground hover:text-foreground">{t('← Back to :label', { label: back.label })}</a>
        <h1 className="mb-6 mt-2 break-words text-2xl font-bold">{title}</h1>
        <ProfileSetupStep setup={setup} onDone={() => setSetup(null)} />
      </> : (
        <UploadGrid
          destination={destination}
          onDestinationChange={changeDestination}
          profile={upload.profile}
          events={upload.events}
          eventUploadsRequireReview={upload.event_uploads_require_review}
          collections={upload.collections}
          library={libraryTerms()}
          heading={title}
          back={back}
          sharedFiles={sharedFiles}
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
