import { useState } from 'react';
import { toast } from 'sonner';

import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';

/** The server deletes at most this many per request; a few rounds cover any realistic backlog. */
const MAX_ROUNDS = 20;

interface DiscardResponse {
  deleted_count?: number;
  remaining?: number;
}

interface DiscardUnsubmittedButtonProps {
  /** How many unsubmitted uploads there are, for the confirmation. */
  count: number;
  /** Only this upload session's files; every unsubmitted upload when absent. */
  uploadBatch?: string;
  label?: string;
  onDiscarded: (deleted: number) => void;
}

/**
 * "Delete all not submitted": deletes the owner's uploads that were never
 * submitted (still visible only to them), after a confirmation. Submitted
 * media is never touched; the server selects only unsubmitted rows.
 */
export function DiscardUnsubmittedButton({ count, uploadBatch, label = t('Delete all not submitted'), onDiscarded }: DiscardUnsubmittedButtonProps) {
  const [open, setOpen] = useState(false);
  const [busy, setBusy] = useState(false);

  const discard = async (): Promise<void> => {
    setBusy(true);
    let deleted = 0;
    try {
      for (let round = 0; round < MAX_ROUNDS; round++) {
        const response = await fetchWrapper.delete('/api/uploads/unsubmitted', uploadBatch ? { upload_batch: uploadBatch } : undefined) as DiscardResponse;
        deleted += response.deleted_count ?? 0;
        if ((response.remaining ?? 0) === 0) break;
        if (round === MAX_ROUNDS - 1 || !response.deleted_count) {
          throw new Error(t('Some uploads remain private. Refresh and try again to delete the rest.'));
        }
      }
      toast.success(tc('Deleted 1 upload.|Deleted :count uploads.', deleted));
      setOpen(false);
      onDiscarded(deleted);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : t('Could not delete the uploads.'));
      if (deleted > 0) onDiscarded(deleted);
    } finally {
      setBusy(false);
    }
  };

  return (
    <AlertDialog open={open} onOpenChange={(next) => { if (!busy) setOpen(next); }}>
      <AlertDialogTrigger asChild>
        <Button type="button" size="sm" variant="outline" className="text-destructive">{label}</Button>
      </AlertDialogTrigger>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{tc('Delete :count upload you haven’t submitted?|Delete :count uploads you haven’t submitted?', count)}</AlertDialogTitle>
          <AlertDialogDescription>
            {!uploadBatch ? tc('This deletes all unsubmitted uploads across all batches, including uploads hidden by filters. Only you can see it. Anything you’ve already submitted stays as it is.|This deletes all unsubmitted uploads across all batches, including uploads hidden by filters. Only you can see them. Anything you’ve already submitted stays as it is.', count) : tc('Only you can see it. Anything you’ve already submitted stays as it is.|Only you can see them. Anything you’ve already submitted stays as it is.', count)}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel disabled={busy}>{t('Cancel')}</AlertDialogCancel>
          <Button type="button" variant="destructive" onClick={() => { void discard(); }} disabled={busy}>
            {busy ? t('Deleting…') : tc('Delete :count upload|Delete :count uploads', count)}
          </Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}
