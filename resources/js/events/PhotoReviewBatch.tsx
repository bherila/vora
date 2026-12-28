import { Check } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { StoredHeifImage } from '@/admin/HeifOriginalReview';
import { reviewRequest, runReviewBatch } from '@/admin/mediaReview';
import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';

interface Props {
  photos: Candidate[];
  single: boolean;
  onCancel: () => void;
  onFinished: () => void;
}

interface Candidate {
  id: number;
  name: string;
  previews: { label: string; src: string; original?: boolean }[];
  version: string;
  reviewUrl: string;
  heif: Pick<EventMediaItem, 'mime_type' | 'url'> & { download_url: string; size_bytes: number | null; original_filename: string } | null;
}

export function candidates(items: EventMediaItem[]): Candidate[] {
  return items.flatMap((item) => {
    const review = item.review;
    const src = review?.requires_original_check ? review.original_url : review?.batch_original_url;
    if (item.type !== 'photo' || item.purpose !== 'event' || item.upload_status !== 'ready'
      || item.submitted === false || item.live || !review?.pending || !review.review_version
      || review.preparing || !src || (review.requires_original_check && !review.display_url)) return [];
    const heif = review.requires_original_check ? {
      download_url: src, url: item.url, size_bytes: review.original_size_bytes,
      original_filename: review.original_filename, mime_type: item.mime_type,
    } : null;
    const previews: Candidate['previews'] = [{ label: t('Original'), src, original: true }];
    if (item.thumbnail_url) previews.push({ label: t('Thumbnail'), src: item.thumbnail_url });
    if (review.display_url) previews.push({ label: t('Display'), src: review.display_url });
    return [{ id: item.id, name: item.title || review.original_filename || t('Photo'), previews, heif, version: review.review_version, reviewUrl: review.review_url }];
  });
}

/** Freeze the current page on open. Polling and newly uploaded photos cannot expand a batch. */
export function PhotoReviewBatch({ photos, single, onFinished, onCancel }: Props) {
  const [images, setImages] = useState<Record<string, 'loaded' | 'failed'>>({});
  const [excluded, setExcluded] = useState<number[]>([]);
  const [confirmed, setConfirmed] = useState(single);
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
    const errors = await runReviewBatch(selected, async (photo) => {
      const response: unknown = await fetchWrapper.post(...reviewRequest(photo.reviewUrl, photo.version, photo.heif ? { action: 'approve', pendingEventReview: true, note: '' } : { action: 'approve', pendingEventPhoto: true }));
      return typeof response === 'object' && response !== null && 'success' in response && response.success === true
        ? null : t('Approval was not confirmed.');
    }, (done) => setProgress({ done, total }));
    const approved = total - errors.length;
    running.current = false;
    setProgress(null);
    if (approved === total) toast.success(tc('Approved :approved photo.|Approved :approved photos.', total, { approved }));
    else toast.error(tc('Approved :approved of :count photo. Review the remaining items again.|Approved :approved of :count photos. Review the remaining items again.', total, { approved }));
    onFinished();
  };

  return <Dialog open onOpenChange={(open) => { if (!open && !running.current) onCancel(); }}>
      <DialogContent className="flex max-h-[90dvh] flex-col overflow-hidden sm:max-w-3xl" showCloseButton={!progress}>
        <DialogHeader>
          <DialogTitle>{single ? t('Approve photo') : t('Approve photos')}</DialogTitle>
          <DialogDescription>
            {t('Compare the original with the copies attendees see. HEIC originals are checked automatically.')}{!single ? ` ${t('Tap a photo to leave it pending. Review videos and Live Photos individually.')}` : ''}
          </DialogDescription>
        </DialogHeader>
        <div className="flex min-h-0 flex-col gap-2 overflow-y-auto p-1">
          {photos.map((photo) => {
            const state = stateOf(photo);
            const checked = state === 'selected';
            return <button key={photo.id} type="button" aria-label={photo.name} aria-pressed={checked}
              className="relative flex w-full shrink-0 gap-1 overflow-hidden rounded-lg bg-muted focus-visible:ring-2 focus-visible:ring-ring aria-pressed:ring-2 aria-pressed:ring-primary"
              disabled={single || !state || state === 'failed' || !!progress}
              onClick={() => {
                setConfirmed(false);
                setExcluded((ids) => checked ? [...ids, photo.id] : ids.filter((id) => id !== photo.id));
              }}>
              {photo.previews.map(({ label, src, original }) => {
                const key = `${photo.id}-${label}`;
                const alt = `${label} ${photo.name}`;
                const loaded = (): void => setImages((current) => ({ ...current, [key]: current[key] ?? 'loaded' }));
                const failed = (): void => setImages((current) => ({ ...current, [key]: 'failed' }));
                const className = 'aspect-square max-h-60 w-full object-contain';
                return <span key={key} className="min-w-0 flex-1 text-xs">
                  {label}
                  {photo.heif && original
                    ? <StoredHeifImage item={photo.heif} alt={alt} className={className} onVerified={loaded} onFailed={failed} />
                    : <ProtectedImage src={src} alt={alt} className={className} onLoad={loaded} onError={failed} />}
                </span>;
              })}
              {checked && <span className="absolute right-2 top-2 rounded-full bg-primary p-1 text-primary-foreground"><Check aria-hidden="true" className="size-4" /></span>}
              {!checked && <span className="absolute inset-x-0 bottom-0 bg-black/75 p-1 text-xs text-white">
                {state === 'failed' ? t('Preview unavailable') : state === 'excluded' ? t('Leave pending') : t('Loading…')}
              </span>}
            </button>;
          })}
        </div>
        {!single && !progress && <label className="flex items-center gap-2 text-sm">
          <Checkbox checked={confirmed} disabled={loading > 0 || !selected.length} onCheckedChange={setConfirmed} />
          {t('I checked the originals and copies for the selected photos.')}
        </label>}
        <DialogFooter className="items-center">
          {progress ? <p role="status">{tc('Processing :done of :count photos…', progress.total, { done: progress.done })}</p> : <>
            <Button variant="outline" onClick={onCancel}>{t('Cancel')}</Button>
            {loading > 0 && <span role="status" className="mr-auto text-sm text-muted-foreground">{tc('Loading :loading of :count previews…', photos.length, { loading })}</span>}
            <Button disabled={loading > 0 || !selected.length || !confirmed} onClick={() => void approve()}>
              {tc('Approve :count photo|Approve :count photos', selected.length)}
            </Button>
          </>}
        </DialogFooter>
      </DialogContent>
  </Dialog>;
}
