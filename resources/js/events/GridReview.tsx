import { Check, Images, X } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { reviewRequest, runReviewBatch } from '@/admin/mediaReview';
import { RejectMediaDialog } from '@/admin/MediaReviewControls';
import { Button } from '@/components/ui/button';
import { candidates, PhotoReviewBatch } from '@/events/PhotoReviewBatch';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';

export function pendingUpload(item: EventMediaItem): item is EventMediaItem & { review: NonNullable<EventMediaItem['review']> } {
  return item.purpose === 'event' && item.upload_status === 'ready' && item.submitted !== false
    && !!item.review?.pending && !!item.review.review_version;
}

type Batch = { action: 'approve'; photos: ReturnType<typeof candidates>; single: boolean }
  | { action: 'reject'; targets: { url: string; version: string }[]; rejectsCopies: boolean; single: boolean };

/** Keep the exact selection and review versions even if a poll replaces the tiles. */
export function useGridReview(enabled: boolean, onFinished: () => void) {
  const [batch, setBatch] = useState<Batch | null>(null);
  const [rejecting, setRejecting] = useState(false);
  const running = useRef(false);
  const close = (): void => setBatch(null);
  const finish = (): void => { close(); onFinished(); };
  const reject = async (note: string): Promise<void> => {
    if (batch?.action !== 'reject' || running.current) return;
    running.current = true;
    setRejecting(true);
    const errors = await runReviewBatch(batch.targets, async ({ url, version }) => {
      const response: unknown = await fetchWrapper.post(...reviewRequest(url, version, { action: 'reject', note, pendingEventReview: true }));
      return typeof response === 'object' && response !== null && 'success' in response && response.success === true ? null : t('Rejection was not confirmed.');
    });
    const total = batch.targets.length;
    if (!errors.length) toast.success(tc('Rejected :count upload.|Rejected :count uploads.', total));
    else toast.error(tc('Rejected :total of :count. Check the refreshed queue.', total, { total: total - errors.length }));
    running.current = false;
    setRejecting(false);
    finish();
  };

  const actions = (items: EventMediaItem[], placement: 'tile' | 'details' | 'selection' | 'page') => {
    if (!enabled) return null;
    const pending = items.filter(pendingUpload);
    if (!pending.length) return null;
    const photos = candidates(pending);
    const single = placement === 'tile' || placement === 'details';
    const approve = (): void => setBatch({ action: 'approve', photos, single });
    if (placement === 'page') return photos.length > 0 && <Button onClick={approve}>
      <Images aria-hidden="true" />{t('Review photos in bulk')}
    </Button>;
    const ask = (): void => setBatch({
      action: 'reject', single, rejectsCopies: pending.some(({ review }) => review.rejects_copies),
      targets: pending.map(({ review }) => ({ url: review.review_url, version: review.review_version })),
    });
    if (!single) return <>
      {photos.length > 0 && <Button size="sm" onClick={approve}>{tc('Approve selected (:count)', photos.length)}</Button>}
      <Button size="sm" variant="destructive" onClick={ask}>{tc('Reject selected (:count)', pending.length)}</Button>
      {photos.length < pending.length && <span className="text-xs">{t('Open the other uploads individually to approve.')}</span>}
    </>;
    const item = pending[0]!;
    const name = item.title || item.review.original_filename;
    const tile = placement === 'tile';
    return <div className={tile ? 'pointer-events-none absolute inset-x-0 bottom-0 flex justify-between gap-1 bg-gradient-to-t from-black/70 p-1' : 'flex flex-wrap gap-1'}>
      {photos.length > 0 && <Button type="button" size={tile ? 'icon' : 'sm'} className="pointer-events-auto rounded-full bg-emerald-700 text-white hover:bg-emerald-800"
        aria-label={t('Approve :name', { name })} title={t('Approve')} onClick={approve}>{tile ? <Check aria-hidden="true" /> : t('Approve')}</Button>}
      <Button type="button" size={tile ? 'icon' : 'sm'} variant="destructive" className="pointer-events-auto ml-auto rounded-full"
        aria-label={t('Reject :name', { name })} title={t('Reject')} onClick={ask}>{tile ? <X aria-hidden="true" /> : t('Reject')}</Button>
    </div>;
  };

  const dialog = batch?.action === 'approve'
    ? <PhotoReviewBatch photos={batch.photos} single={batch.single} onCancel={close} onFinished={finish} />
    : batch && <RejectMediaDialog rejectsCopies={batch.rejectsCopies} count={batch.single ? undefined : batch.targets.length} busy={rejecting} onCancel={close} onReject={(reason) => void reject(reason)} />;
  return { actions, dialog };
}
