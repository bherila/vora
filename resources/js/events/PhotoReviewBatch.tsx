import { Check, Images } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

interface Props {
  items: EventMediaItem[];
  onFinished: () => void;
}

interface Candidate {
  id: number;
  name: string;
  src: string;
  version: string;
}

function candidates(items: EventMediaItem[]): Candidate[] {
  return items.flatMap((item) => {
    const review = item.review;
    const src = item.thumbnail_url || item.url;
    if (item.type !== 'photo' || item.purpose !== 'event' || item.upload_status !== 'ready'
      || item.submitted === false || item.live || !review?.pending || !review.batch_eligible || !review.review_version
      || review.preparing || review.requires_original_check !== false || !src) return [];
    return [{ id: item.id, name: item.title || review.original_filename || 'Photo', src, version: review.review_version }];
  });
}

/** Freeze the current page on open. Polling and newly uploaded photos cannot expand a batch. */
export function PhotoReviewBatch({ items, onFinished }: Props) {
  const available = candidates(items);
  const [photos, setPhotos] = useState<Candidate[]>([]);
  const [states, setStates] = useState<Record<number, 'selected' | 'excluded' | 'failed'>>({});
  const [progress, setProgress] = useState<{ done: number; total: number } | null>(null);
  const running = useRef(false);
  const loading = photos.filter((photo) => !states[photo.id]).length;
  const selected = photos.filter((photo) => states[photo.id] === 'selected');

  const approve = async (): Promise<void> => {
    if (running.current || loading || !selected.length) return;
    running.current = true;
    const total = selected.length;
    setProgress({ done: 0, total });
    let next = 0;
    let approved = 0;
    let done = 0;
    const worker = async () => {
      while (next < total) {
        const photo = selected[next++]!;
        try {
          const response: unknown = await fetchWrapper.post(`/api/admin/media/${photo.id}/moderate`, {
            action: 'approve', pending_event_photo: true, review_version: photo.version,
          });
          if (typeof response === 'object' && response !== null && 'success' in response && response.success === true) approved += 1;
        } catch {
          // A conflict or lost response needs a fresh queue, never a blind retry.
        }
        done += 1;
        setProgress({ done, total });
      }
    };
    await Promise.all(Array.from({ length: Math.min(total, 4) }, worker));
    running.current = false;
    setProgress(null);
    setPhotos([]);
    if (approved === total) toast.success(`Approved ${approved} ${total === 1 ? 'photo' : 'photos'}.`);
    else toast.error(`Approved ${approved} of ${total} ${total === 1 ? 'photo' : 'photos'}. Review the remaining items again.`);
    onFinished();
  };

  if (!available.length && !photos.length) return null;
  return <>
    <Button onClick={() => { setStates({}); setPhotos(available); }}>
      <Images aria-hidden="true" />Review photos in bulk
    </Button>
    <Dialog open={photos.length > 0} onOpenChange={(open) => { if (!open && !running.current) setPhotos([]); }}>
      <DialogContent className="flex max-h-[90dvh] flex-col overflow-hidden sm:max-w-3xl" showCloseButton={!progress}>
        <DialogHeader>
          <DialogTitle>Approve photos</DialogTitle>
          <DialogDescription>
            Review this page and tap any photo to leave it pending. Videos, Live Photos and photos requiring an original check are reviewed individually.
          </DialogDescription>
        </DialogHeader>
        <div className="grid min-h-0 grid-cols-2 gap-2 overflow-y-auto p-1 sm:grid-cols-4">
          {photos.map((photo) => {
            const state = states[photo.id];
            const checked = state === 'selected';
            return <button key={photo.id} type="button" aria-label={photo.name} aria-pressed={checked}
              className="relative aspect-square w-full overflow-hidden rounded-lg bg-muted focus-visible:ring-2 focus-visible:ring-ring aria-pressed:ring-2 aria-pressed:ring-primary"
              disabled={!state || state === 'failed' || !!progress}
              onClick={() => setStates((current) => ({ ...current, [photo.id]: checked ? 'excluded' : 'selected' }))}>
              <ProtectedImage src={photo.src} alt={`Preview ${photo.name}`} className="size-full object-contain"
                onLoad={() => setStates((current) => ({ ...current, [photo.id]: current[photo.id] ?? 'selected' }))}
                onError={() => setStates((current) => ({ ...current, [photo.id]: 'failed' }))} />
              {checked && <span className="absolute right-2 top-2 rounded-full bg-primary p-1 text-primary-foreground"><Check aria-hidden="true" className="size-4" /></span>}
              {!checked && <span className="absolute inset-x-0 bottom-0 bg-black/75 p-1 text-xs text-white">
                {state === 'failed' ? 'Preview unavailable' : state === 'excluded' ? 'Leave pending' : 'Loading…'}
              </span>}
            </button>;
          })}
        </div>
        <DialogFooter className="items-center">
          {progress ? <p role="status">Processing {progress.done} of {progress.total} photos…</p> : <>
            <Button variant="outline" onClick={() => setPhotos([])}>Cancel</Button>
            {loading > 0 && <span role="status" className="mr-auto text-sm text-muted-foreground">Loading {loading} of {photos.length} previews…</span>}
            <Button disabled={loading > 0 || !selected.length} onClick={() => void approve()}>
              Approve {selected.length} {selected.length === 1 ? 'photo' : 'photos'}
            </Button>
          </>}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </>;
}
