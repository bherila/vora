import { useId, useState } from 'react';

import { REVIEW_NOTE_LIMIT,type ReviewAction } from '@/admin/mediaReview';
import { AlertDialog, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

interface RejectProps {
  busy: boolean;
  count?: number | undefined;
  note?: string | undefined;
  onReject: (reason: string) => void;
}

export function RejectMediaButton({ busy, count, note, onReject }: RejectProps) {
  const [open, setOpen] = useState(false);
  const disabled = busy || count === 0;
  return <>
    <Button type="button" size="sm" variant="destructive" disabled={disabled} onClick={() => setOpen(true)}>
      {count === undefined ? 'Reject' : 'Reject selected'}
    </Button>
    {open && <RejectMediaDialog busy={busy} count={count} note={note} onReject={(reason) => { setOpen(false); onReject(reason); }} onCancel={() => setOpen(false)} />}
  </>;
}

export function RejectMediaDialog({ busy, count, note, onReject, onCancel }: RejectProps & { onCancel: () => void }) {
  const [reason, setReason] = useState(note ?? '');
  const id = useId();
  return <AlertDialog open onOpenChange={(open) => { if (!open && !busy) onCancel(); }}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{count === undefined ? 'Reject this upload?' : `Reject ${count} ${count === 1 ? 'item' : 'items'}?`}</AlertDialogTitle>
          <AlertDialogDescription>
            Rejection hides the upload and removes its processing copies. Other uploads sharing the same verified original will also be rejected.
          </AlertDialogDescription>
        </AlertDialogHeader>
        <Label htmlFor={id}>Reason for rejection (optional)</Label>
        <Textarea id={id} rows={3} maxLength={REVIEW_NOTE_LIMIT} value={reason ?? ''} onChange={(event) => setReason(event.target.value)} />
        {count !== undefined && <p className="text-sm text-muted-foreground">This reason applies to selected items without a review note. Each item keeps its own note.</p>}
        <AlertDialogFooter>
          <AlertDialogCancel disabled={busy}>Cancel</AlertDialogCancel>
          <Button type="button" variant="destructive" disabled={busy || count === 0} onClick={() => onReject(reason)}>Confirm rejection</Button>
        </AlertDialogFooter>
      </AlertDialogContent>
  </AlertDialog>;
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
      <Button type="button" size="sm" disabled={busy || !canApprove} onClick={() => void onReview('approve', note)}>{restore ? 'Restore visibility' : 'Approve'}</Button>
      <RejectMediaButton busy={busy} note={note} onReject={(reason) => {
        onNoteChange(reason);
        void onReview('reject', reason);
      }} />
    </div>
  </>;
}
