import { type ReactNode, useId, useState } from 'react';

import { REVIEW_NOTE_LIMIT, type ReviewAction } from '@/admin/mediaReview';
import { statusLabel } from '@/admin/status-labels';
import { AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';

/** What the rejection dialog says: its question and what rejecting does. */
export interface RejectCopy {
  title: string;
  description: ReactNode;
}

interface RejectDialogProps extends RejectCopy {
  busy: boolean;
  /** Blocks confirming, as when a bulk selection is empty. */
  disabled?: boolean | undefined;
  /** The reason the field starts with. */
  note?: string | undefined;
  /** Shown under the reason field. */
  hint?: ReactNode;
  onReject: (reason: string) => void;
  onCancel: () => void;
}

/** Asks before rejecting, and takes the reason recorded with it. */
export function RejectDialog({ busy, disabled = false, title, description, note, hint, onReject, onCancel }: RejectDialogProps) {
  const [reason, setReason] = useState(note ?? '');
  const id = useId();
  return <AlertDialog open onOpenChange={(open) => { if (!open && !busy) onCancel(); }}>
    <AlertDialogContent>
      <AlertDialogHeader>
        <AlertDialogTitle>{title}</AlertDialogTitle>
        <AlertDialogDescription>{description}</AlertDialogDescription>
      </AlertDialogHeader>
      <Label htmlFor={id}>Reason for rejection (optional)</Label>
      <Textarea id={id} rows={3} maxLength={REVIEW_NOTE_LIMIT} value={reason} onChange={(event) => setReason(event.target.value)} />
      {hint}
      <AlertDialogFooter>
        <AlertDialogCancel disabled={busy}>Cancel</AlertDialogCancel>
        <Button type="button" variant="destructive" disabled={busy || disabled} onClick={() => onReject(reason)}>Confirm rejection</Button>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>;
}

interface RejectButtonProps extends RejectCopy {
  busy: boolean;
  disabled?: boolean | undefined;
  label?: string | undefined;
  note?: string | undefined;
  hint?: ReactNode;
  onReject: (reason: string) => void;
}

/** A Reject button that opens {@link RejectDialog}; the dialog starts fresh each time. */
export function RejectButton({ busy, disabled = false, label = 'Reject', note, onReject, ...copy }: RejectButtonProps) {
  const [open, setOpen] = useState(false);
  return <>
    <Button type="button" size="sm" variant="destructive" disabled={busy || disabled} onClick={() => setOpen(true)}>
      {label}
    </Button>
    {open && <RejectDialog {...copy} busy={busy} disabled={disabled} note={note} onReject={(reason) => { setOpen(false); onReject(reason); }} onCancel={() => setOpen(false)} />}
  </>;
}

interface ReviewControlsProps {
  busy: boolean;
  canApprove: boolean;
  canReject?: boolean | undefined;
  approveLabel?: string | undefined;
  note: string;
  onNoteChange: (note: string) => void;
  onReview: (action: ReviewAction, note: string) => Promise<void>;
  reject: RejectCopy;
}

/**
 * The review actions every admin queue shares: an optional note for the
 * record, Approve, and Reject, which asks first and takes a reason.
 */
export function ReviewControls({ busy, canApprove, canReject = true, approveLabel = 'Approve', note, onNoteChange, onReview, reject }: ReviewControlsProps) {
  const [noteOpen, setNoteOpen] = useState(false);
  const id = useId();
  return <>
    {noteOpen || note
      ? <div className="grid gap-1">
        <Label htmlFor={id}>Note for the review record (optional)</Label>
        <Input id={id} maxLength={REVIEW_NOTE_LIMIT} disabled={busy} value={note} onChange={(event) => onNoteChange(event.target.value)} />
      </div>
      : <button type="button" disabled={busy} className="w-fit text-xs underline underline-offset-4" onClick={() => setNoteOpen(true)}>Add a note</button>}
    <div className="grid grid-cols-2 gap-2">
      <Button type="button" size="sm" disabled={busy || !canApprove} onClick={() => void onReview('approve', note)}>{approveLabel}</Button>
      <RejectButton {...reject} busy={busy} disabled={!canReject} note={note} onReject={(reason) => {
        onNoteChange(reason);
        void onReview('reject', reason);
      }} />
    </div>
  </>;
}

interface ReviewListStateProps {
  loading: boolean;
  empty: boolean;
  emptyText: string;
  children: ReactNode;
}

/** A review list's loading and empty states: the empty text only once loading is done. */
export function ReviewListState({ loading, empty, emptyText, children }: ReviewListStateProps) {
  if (loading) {
    return <div role="status" className="flex items-center gap-2 text-sm text-muted-foreground">
      <Spinner size="small" aria-hidden="true" />
      Loading…
    </div>;
  }
  if (empty) return <p className="text-sm text-muted-foreground">{emptyText}</p>;
  return <>{children}</>;
}

/** "No stories to review.", "No rejected stories." or "No stories yet." for a status filter. */
export function emptyReviewText(noun: string, filter: string): string {
  if (filter === 'pending') return `No ${noun} to review.`;
  if (filter === 'all') return `No ${noun} yet.`;
  return `No ${statusLabel(filter).toLowerCase()} ${noun}.`;
}
