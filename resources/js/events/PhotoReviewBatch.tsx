import { Check, Images } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
  previews: { label: string; src: string }[];
  version: string;
}

function candidates(items: EventMediaItem[]): Candidate[] {
  return items.flatMap((item) => {
    const review = item.review;
    const src = review?.batch_original_url;
    if (item.type !== 'photo' || item.purpose !== 'event' || item.upload_status !== 'ready'
      || item.submitted === false || item.live || !review?.pending || !review.review_version
      || review.preparing || review.requires_original_check !== false || !src) return [];
    const previews = [{ label: 'Original', src }];
    if (item.thumbnail_url) previews.push({ label: 'Thumbnail', src: item.thumbnail_url });
    if (review.display_url) previews.push({ label: 'Display', src: review.display_url });
    return [{ id: item.id, name: item.title || review.original_filename || 'Photo', previews, version: review.review_version }];
  });
}

/** Freeze the current page on open. Polling and newly uploaded photos cannot expand a batch. */
export function PhotoReviewBatch({ items, onFinished }: Props) {
  const available = candidates(items);
  const [photos, setPhotos] = useState<Candidate[]>([]);
  const [images, setImages] = useState<Record<string, 'loaded' | 'failed'>>({});
  const [excluded, setExcluded] = useState<number[]>([]);
  const [confirmed, setConfirmed] = useState(false);
  const stateOf = (photo: Candidate) => {
    const states = photo.previews.map(({ label }) => images[`${photo.id}-${label}`]);
    if (states.includes('failed')) return 'failed';
    if (states.some((state) => !state)) return undefined;
    return excluded.includes(photo.id) ? 'excluded' : 'selected';
  };
  const [progress, setProgress] = useState<{ done: number; total: number } | null>(null);
  const running = useRef(false);
  const loading = photos.filter((photo) => !stateOf(photo)).length;
  const selected = photos.filter((photo) => stateOf(photo) === 'selected');

  const approve = async (): Promise<void> => {
    if (running.current || !confirmed || loading || !selected.length) return;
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
    <Button onClick={() => { setImages({}); setExcluded([]); setConfirmed(false); setPhotos(available); }}>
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
        <div className="flex min-h-0 flex-col gap-2 overflow-y-auto p-1">
          {photos.map((photo) => {
            const state = stateOf(photo);
            const checked = state === 'selected';
            return <button key={photo.id} type="button" aria-label={photo.name} aria-pressed={checked}
              className="relative flex w-full shrink-0 gap-1 overflow-hidden rounded-lg bg-muted focus-visible:ring-2 focus-visible:ring-ring aria-pressed:ring-2 aria-pressed:ring-primary"
              disabled={!state || state === 'failed' || !!progress}
              onClick={() => {
                setConfirmed(false);
                setExcluded((ids) => checked ? [...ids, photo.id] : ids.filter((id) => id !== photo.id));
              }}>
              {photo.previews.map(({ label, src }) => {
                const key = `${photo.id}-${label}`;
                return <span key={key} className="min-w-0 flex-1 text-xs">
                  {label}
                  <ProtectedImage src={src} alt={`${label} ${photo.name}`} className="aspect-square max-h-60 w-full object-contain"
                    onLoad={() => setImages((current) => ({ ...current, [key]: current[key] ?? 'loaded' }))}
                    onError={() => setImages((current) => ({ ...current, [key]: 'failed' }))} />
                </span>;
              })}
              {checked && <span className="absolute right-2 top-2 rounded-full bg-primary p-1 text-primary-foreground"><Check aria-hidden="true" className="size-4" /></span>}
              {!checked && <span className="absolute inset-x-0 bottom-0 bg-black/75 p-1 text-xs text-white">
                {state === 'failed' ? 'Preview unavailable' : state === 'excluded' ? 'Leave pending' : 'Loading…'}
              </span>}
            </button>;
          })}
        </div>
        {!progress && <label className="flex items-center gap-2 text-sm">
          <Checkbox checked={confirmed} disabled={loading > 0 || !selected.length} onCheckedChange={setConfirmed} />
          I checked the originals and copies for the selected photos.
        </label>}
        <DialogFooter className="items-center">
          {progress ? <p role="status">Processing {progress.done} of {progress.total} photos…</p> : <>
            <Button variant="outline" onClick={() => setPhotos([])}>Cancel</Button>
            {loading > 0 && <span role="status" className="mr-auto text-sm text-muted-foreground">Loading {loading} of {photos.length} previews…</span>}
            <Button disabled={loading > 0 || !selected.length || !confirmed} onClick={() => void approve()}>
              Approve {selected.length} {selected.length === 1 ? 'photo' : 'photos'}
            </Button>
          </>}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </>;
}
