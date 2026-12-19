import { EyeOff } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import type { MediaItem } from '@/media/types';

export function GalleryRestriction({ item }: { item: MediaItem }) {
  const [busy, setBusy] = useState(false);
  const [requested, setRequested] = useState(false);
  if (!item.gallery_hidden) return null;
  const requestReview = async () => {
    setBusy(true);
    try {
      const result = await fetchWrapper.postResponse(`/api/media/by-ulid/${item.ulid}/request-review`, {});
      if (result.ok) setRequested(true);
      else toast.error('Could not request review. Refresh this item and try again.');
    } catch {
      toast.error('Could not reach the server. Please try again.');
    } finally {
      setBusy(false);
    }
  };
  return (
    <div className="space-y-1 text-sm" role="status">
      <p className="font-medium"><EyeOff aria-hidden className="mr-1 inline" size={15} />Hidden by admin</p>
      <p className="text-xs">You and admins can see this upload.{moduleEnabled('chat') && ' You can still share it in a private chat.'} If an admin clears it, your audience settings still apply.</p>
      {requested || item.review_requested
        ? <span>Review requested</span>
        : <button type="button" disabled={busy} className="underline" onClick={() => void requestReview()}>Request review</button>}
    </div>
  );
}
