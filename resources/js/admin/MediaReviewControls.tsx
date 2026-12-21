import type { ReviewAction } from '@/admin/mediaReview';
import { RejectButton, type RejectCopy, RejectDialog, ReviewControls } from '@/admin/ReviewControls';

const MEDIA_REJECTION = 'Rejection hides the upload and removes its processing copies. Other uploads sharing the same verified original will also be rejected.';

function mediaRejectCopy(count: number | undefined): RejectCopy {
  return {
    title: count === undefined ? 'Reject this upload?' : `Reject ${count} ${count === 1 ? 'item' : 'items'}?`,
    description: MEDIA_REJECTION,
  };
}

function bulkHint(count: number | undefined) {
  return count !== undefined && <p className="text-sm text-muted-foreground">This reason applies to selected items without a review note. Each item keeps its own note.</p>;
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
    label={count === undefined ? 'Reject' : 'Reject selected'}
    note={note}
    hint={bulkHint(count)}
    onReject={onReject}
  />;
}

interface RejectMediaDialogProps extends RejectProps {
  onCancel: () => void;
}

export function RejectMediaDialog({ busy, count, note, onReject, onCancel }: RejectMediaDialogProps) {
  return <RejectDialog {...mediaRejectCopy(count)} busy={busy} disabled={count === 0} note={note} hint={bulkHint(count)} onReject={onReject} onCancel={onCancel} />;
}

interface ReviewProps {
  busy: boolean;
  canApprove: boolean;
  restore?: boolean;
  note: string;
  onNoteChange: (note: string) => void;
  onReview: (action: ReviewAction, note: string) => Promise<void>;
}

export function MediaReviewControls({ busy, canApprove, restore, note, onNoteChange, onReview }: ReviewProps) {
  return <ReviewControls
    busy={busy}
    canApprove={canApprove}
    approveLabel={restore ? 'Restore visibility' : 'Approve'}
    note={note}
    onNoteChange={onNoteChange}
    onReview={onReview}
    reject={mediaRejectCopy(undefined)}
  />;
}
