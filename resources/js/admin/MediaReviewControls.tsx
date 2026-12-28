import type { ReviewAction } from '@/admin/mediaReview';
import { RejectButton, type RejectCopy, RejectDialog, ReviewControls } from '@/admin/ReviewControls';
import { t, tc } from '@/lib/i18n';

const MEDIA_REJECTION = t('Rejection hides the upload and removes its processing copies. Other uploads sharing the same verified original will also be rejected.');
const EVENT_REJECTION = t('Rejection hides the upload and removes its processing copies. Only a site administrator can approve it afterwards.');

function mediaRejectCopy(count: number | undefined, rejectsCopies = true): RejectCopy {
  return {
    title: count === undefined ? t('Reject this upload?') : tc('Reject :count item?|Reject :count items?', count),
    description: rejectsCopies ? MEDIA_REJECTION : EVENT_REJECTION,
  };
}

function bulkHint(count: number | undefined) {
  return count !== undefined && <p className="text-sm text-muted-foreground">{t('This reason applies to selected items without a review note. Each item keeps its own note.')}</p>;
}

interface RejectProps {
  busy: boolean;
  count?: number | undefined;
  note?: string | undefined;
  onReject: (reason: string) => void;
}

export function RejectMediaButton({ busy, count, note, onReject }: RejectProps) {
  return <RejectButton
    {...mediaRejectCopy(count)}
    busy={busy}
    disabled={count === 0}
    label={count === undefined ? t('Reject') : t('Reject selected')}
    note={note}
    hint={bulkHint(count)}
    onReject={onReject}
  />;
}

interface RejectMediaDialogProps extends RejectProps {
  /** False for an Event host, whose rejection covers only the upload itself. */
  rejectsCopies: boolean;
  onCancel: () => void;
}

export function RejectMediaDialog({ busy, count, note, rejectsCopies, onReject, onCancel }: RejectMediaDialogProps) {
  return <RejectDialog {...mediaRejectCopy(count, rejectsCopies)} busy={busy} disabled={count === 0} note={note} hint={bulkHint(count)} onReject={onReject} onCancel={onCancel} />;
}

interface ReviewProps {
  busy: boolean;
  canApprove: boolean;
  restore?: boolean;
  /** False for an Event host, whose rejection covers only the upload itself. */
  rejectsCopies?: boolean;
  note: string;
  onNoteChange: (note: string) => void;
  onReview: (action: ReviewAction, note: string) => Promise<void>;
}

export function MediaReviewControls({ busy, canApprove, restore, rejectsCopies, note, onNoteChange, onReview }: ReviewProps) {
  return <ReviewControls
    busy={busy}
    canApprove={canApprove}
    approveLabel={restore ? t('Restore visibility') : t('Approve')}
    note={note}
    onNoteChange={onNoteChange}
    onReview={onReview}
    reject={mediaRejectCopy(undefined, rejectsCopies)}
  />;
}
