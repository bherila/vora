import { useState } from 'react';

import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { fetchWrapper } from '@/fetchWrapper';
import { formatLocale, t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

/** The appeal fields of an account in Admin → Users. A ban and scoped restrictions share one appeal. */
export interface AppealedAccount {
  id: number;
  name: string;
  display_name: string | null;
  is_banned: boolean;
  ban_appeal_message: string | null;
  ban_appeal_at: string | null;
  /** Sent, unanswered, and there is still a ban or restriction to appeal. */
  appeal_waiting: boolean;
  /** Names the appeal shown here, so a newer one is never closed unread. */
  appeal_version: string | null;
  appeal_reviewed_at: string | null;
  appeal_reviewed_by: string | null;
  appeal_review_note: string | null;
}

interface AppealReviewProps<T extends AppealedAccount> {
  account: T;
  busy: boolean;
  /** The account as the server has it now, after a review or a refusal. */
  onAccount: (account: T) => void;
  /** The appeal was closed; the lists and counts need a refresh. */
  onReviewed: () => void;
}

function formatTime(value: string): string {
  return new Date(value).toLocaleString(formatLocale());
}

/** The account's appeal, what came of it, and the way to answer it with the sanction kept. */
export function AppealReview<T extends AppealedAccount>({ account, busy, onAccount, onReviewed }: AppealReviewProps<T>) {
  const [open, setOpen] = useState(false);
  const [note, setNote] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');

  if (account.ban_appeal_at === null) return null;

  const sanction = account.is_banned ? t('suspension') : t('restriction');
  const close = (): void => {
    setOpen(false);
    setError('');
  };

  const uphold = async (): Promise<void> => {
    setSaving(true);
    setError('');
    try {
      const response = await fetchWrapper.postResponse(`/api/admin/users/${account.id}/appeal/uphold`, {
        appeal_version: account.appeal_version,
        note: note.trim() || null,
      });
      const body = response.data as { data?: T; message?: string } | null;
      if (body?.data) onAccount(body.data);
      if (response.ok) {
        close();
        setNote('');
        onReviewed();
      } else {
        // The dialog stays open: after a changed appeal it now shows the new one.
        setError(body?.message ?? t('The appeal could not be updated. Try again.'));
        // Someone else answered it: the list and its counts are out of date.
        if (body?.data && !body.data.appeal_waiting) onReviewed();
      }
    } catch {
      setError(t('The appeal could not be updated. Check your connection and try again.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <section aria-label={t('Appeal')} className="space-y-2 rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-sm">
      <p className="font-medium">{account.appeal_waiting ? t('Appeal waiting for an answer') : t('Appeal')}</p>
      <p className="whitespace-pre-wrap break-words">{account.ban_appeal_message}</p>
      <p className="text-xs text-muted-foreground">{t('Sent :ban_appeal_at', { ban_appeal_at: formatTime(account.ban_appeal_at) })}</p>
      {account.appeal_reviewed_at !== null && (
        <>
          <p>
            {account.appeal_reviewed_by ? t('Reviewed :appeal_reviewed_at by :appeal_reviewed_by. The :sanction was kept.', { appeal_reviewed_at: formatTime(account.appeal_reviewed_at), appeal_reviewed_by: account.appeal_reviewed_by, sanction }) : t('Reviewed :appeal_reviewed_at. The :sanction was kept.', { appeal_reviewed_at: formatTime(account.appeal_reviewed_at), sanction })}
          </p>
          {account.appeal_review_note && <p className="whitespace-pre-wrap break-words"><span className="font-medium">{t('Admin note:')}</span> {account.appeal_review_note}</p>}
        </>
      )}
      {account.appeal_waiting && (
        <>
          <Button size="sm" variant="outline" disabled={busy} onClick={() => setOpen(true)}>{t('Keep :sanction…', { sanction })}</Button>
          <p className="text-xs text-muted-foreground">
            {account.is_banned ? t('Lifting the suspension answers the appeal too.') : t('Lifting every restriction answers the appeal too.')}
          </p>
        </>
      )}

      <Dialog open={open} onOpenChange={(next) => { if (!next && !saving) close(); }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('Keep the :sanction?', { sanction })}</DialogTitle>
            <DialogDescription>
              {tx('This marks the appeal from :value as reviewed. They will see that it was reviewed, when, and that the :sanction stays, but not who reviewed it. They can send a new appeal.', { value: <strong>{account.display_name ?? account.name}</strong>, sanction })}
            </DialogDescription>
          </DialogHeader>
          {error && <p role="alert" className="rounded border border-destructive bg-destructive/10 p-3 text-sm text-destructive">{error}</p>}
          <blockquote aria-label={t('Their appeal')} className="max-h-48 overflow-y-auto whitespace-pre-wrap break-words border-l-2 pl-3 text-sm">
            {account.ban_appeal_message}
          </blockquote>
          {account.appeal_waiting && (
            <div className="space-y-2">
              <Label htmlFor="appeal-review-note">{t('Note for admins (optional)')}</Label>
              <Textarea id="appeal-review-note" rows={3} maxLength={5000} value={note} onChange={(event) => setNote(event.target.value)} />
              <p className="text-xs text-muted-foreground">{t('They never see this note.')}</p>
            </div>
          )}
          <DialogFooter>
            <Button variant="outline" disabled={saving} onClick={close}>{account.appeal_waiting ? t('Cancel') : t('Close')}</Button>
            {account.appeal_waiting && (
              <Button disabled={saving} onClick={() => void uphold()}>{t('Mark reviewed, keep :sanction', { sanction })}</Button>
            )}
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </section>
  );
}
