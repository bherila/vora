import { type ComponentProps, useState } from 'react';

import { MediaUploader } from '@/media/MediaUploader';
import type { MediaUploadDestination } from '@/media/uploadDestination';

type HarnessProps = Partial<Omit<ComponentProps<typeof MediaUploader>, 'onDestinationChange'>> & {
  onDestinationChange?: (destination: MediaUploadDestination) => void;
};

/**
 * The uploader as the page mounts it, holding the destination the picker
 * chooses. Defaults to a profile upload with no personas, Events or Library.
 */
export function UploaderHarness({ destination: initial = { kind: 'profile' }, onDestinationChange, ...props }: HarnessProps) {
  const [destination, setDestination] = useState<MediaUploadDestination>(initial);

  return (
    <MediaUploader
      profile={{ characters: [], last_interest_ids: [] }}
      events={null}
      eventUploadsRequireReview
      collections={null}
      libraryName="Library"
      {...props}
      destination={destination}
      onDestinationChange={(next) => { setDestination(next); onDestinationChange?.(next); }}
    />
  );
}
