import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { readInitialData } from '@/initialData';
import { type CharacterOption, MediaUploadDialog } from '@/media/MediaUploadDialog';
import { type ProfileSetupData, ProfileSetupStep } from '@/media/ProfileSetupStep';

interface MediaUploadBootstrap {
  characters: CharacterOption[];
  last_interest_ids: number[];
}

/**
 * The full-page profile uploader: files on the left, who sees them on the
 * right. Unlike the dialog, a long batch doesn't hold the rest of the screen
 * behind a modal.
 */
export function MediaUploadPage() {
  const initial = readInitialData<{ mediaUpload?: MediaUploadBootstrap; profileSetup?: ProfileSetupData | null }>();
  const context = initial.mediaUpload;
  // Asked before uploading until the profile is saved, never while browsing.
  const [setup, setSetup] = useState(initial.profileSetup ?? null);

  // A split form: the browsing width lets files and sharing sit side by side,
  // while each column stays narrow enough to read. It stacks on small screens.
  return (
    <div className={`${BROWSING_PAGE_WIDTH} px-4 py-6`}>
      <a href="/me" className="text-sm text-muted-foreground hover:text-foreground">&larr; Back to your profile</a>
      <h1 className="mt-2 text-2xl font-bold">Upload photos &amp; videos</h1>
      <p className="mb-6 text-muted-foreground">Add files, then choose who sees them. You can keep adding files while uploads run.</p>
      {setup ? (
        <ProfileSetupStep setup={setup} onDone={() => setSetup(null)} />
      ) : (
        <MediaUploadDialog
          presentation="page"
          characters={context?.characters ?? []}
          lastInterestIds={context?.last_interest_ids ?? []}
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
