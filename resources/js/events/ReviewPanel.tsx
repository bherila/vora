import { useState } from 'react';

import { HeifOriginalReview } from '@/admin/HeifOriginalReview';
import { type ReviewAction, reviewRequest } from '@/admin/mediaReview';
import { MediaReviewControls } from '@/admin/MediaReviewControls';
import { ProtectedImage } from '@/components/protected-image';
import { eventError, type EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

export type { ReviewAction } from '@/admin/mediaReview';

interface ReviewPanelProps {
  item: EventMediaItem & { review: NonNullable<EventMediaItem['review']> };
  onModerated: (action: ReviewAction) => void;
}

/**
 * Approve or reject a pending Event upload from the viewer. Keeps the admin
 * moderation rule that a HEIC/HEIF photo's stored
 * original is decoded and checked before approval.
 */
export function ReviewPanel({ item, onModerated }: ReviewPanelProps) {
  const [originalChecked, setOriginalChecked] = useState(!item.review.requires_original_check);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState<ReviewAction | null>(null);
  const [error, setError] = useState('');

  const preparing = item.review.preparing === true;
  const moderate = async (action: ReviewAction, reason: string): Promise<void> => {
    if (action === 'approve' && (!originalChecked || preparing)) return;
    setBusy(action);
    setError('');
    try {
      await fetchWrapper.post(...reviewRequest(item.review.review_url, item.review.review_version, { action, note: reason }));
      onModerated(action);
    } catch (failure) {
      setError(eventError(failure));
    } finally {
      setBusy(null);
    }
  };

  return <section aria-label={t('Review this upload')} className="grid gap-3 rounded-md border border-amber-500/50 bg-amber-500/5 p-3">
    <p className="text-sm">{tx('<span>Awaiting review.</span> Only organizers and the uploader can see it until it is approved.', { span: (text) => <span className="font-medium">{text}</span> })}</p>
    {item.review.requires_original_check && <>
      <HeifOriginalReview automatic item={{ download_url: item.review.original_url, url: item.url, size_bytes: item.review.original_size_bytes, original_filename: item.review.original_filename, mime_type: item.mime_type }} onVerified={() => setOriginalChecked(true)} />
    </>}
    {!item.review.requires_original_check && item.review.display_url && <figure className="grid gap-1">
      <ProtectedImage src={item.review.display_url} alt={t('Display copy of :original_filename', { original_filename: item.review.original_filename })} className="max-h-40 w-full rounded-md bg-muted object-contain" />
      <figcaption className="text-xs text-muted-foreground">{t('Display copy attendees see in the viewer: check it too.')}</figcaption>
    </figure>}
    {preparing && <p className="text-xs text-muted-foreground">{t('Preparing this video for review. Approval opens in a moment.')}</p>}
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <MediaReviewControls busy={busy !== null} canApprove={originalChecked && !preparing} rejectsCopies={item.review.rejects_copies} note={note} onNoteChange={setNote} onReview={moderate} />
  </section>;
}
