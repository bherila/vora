import { useId, useState } from 'react';

import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { t } from '@/lib/i18n';

export type ReportAction = 'dismiss' | 'delete_item' | 'suspend_owner' | 'legal_hold_owner';

export const ACTION_LABELS: Record<ReportAction, string> = {
  dismiss: t('Dismiss'),
  delete_item: t('Remove content'),
  suspend_owner: t('Remove content and suspend…'),
  legal_hold_owner: t('Remove content and place legal hold…'),
};

/** The server's limit for each text field. */
const TEXT_LIMIT = 1000;

export interface ReportActionInput {
  action: ReportAction;
  notes: string | null;
  reason_for_person: string | null;
}

interface ReportActionsProps {
  /** What was reported, or null when it no longer exists. */
  item: { type: string; deleted: boolean } | null;
  owner: { display_name: string } | null;
  busy: boolean;
  onAct: (input: ReportActionInput) => void;
}

function clean(text: string): string | null {
  const trimmed = text.trim();
  return trimmed === '' ? null : trimmed;
}

/**
 * The actions on an open report. Everything but Dismiss asks first, and lists
 * what will happen, because each also removes the reported content and the
 * account actions reach everything the person posted.
 */
export function ReportActions({ item, owner, busy, onAct }: ReportActionsProps) {
  const notesId = useId();
  const reasonId = useId();
  const [notes, setNotes] = useState('');
  const [reasonForPerson, setReasonForPerson] = useState('');
  const [pending, setPending] = useState<Exclude<ReportAction, 'dismiss'> | null>(null);

  // A reported profile is not content to remove, and a removed item is gone.
  const removesItem = item !== null && item.type !== 'user' && !item.deleted;
  const name = owner?.display_name ?? t('this person');

  const submit = (action: ReportAction): void => {
    setPending(null);
    onAct({
      action,
      notes: clean(notes),
      reason_for_person: action === 'suspend_owner' ? clean(reasonForPerson) : null,
    });
  };

  const consequences: string[] = [];
  if (removesItem) {
    consequences.push(t('The reported item is removed.'));
  }
  consequences.push(t('Other open reports about this item are resolved too.'));
  if (pending === 'suspend_owner') {
    consequences.push(t(':name\'s account is suspended, and everything they posted is hidden.', { name }));
    consequences.push(t('They can still sign in, to read the ban notice, appeal, or delete their account.'));
  }
  if (pending === 'legal_hold_owner') {
    consequences.push(t(':name\'s account is placed on legal hold: it cannot be deleted, by them or by an admin, until the hold is released.', { name }));
    consequences.push(t('Their account is not suspended, and their other content stays up.'));
  }

  const title = pending === 'suspend_owner'
    ? t('Remove content and suspend :name?', { name })
    : pending === 'legal_hold_owner'
      ? t('Remove content and place :name on legal hold?', { name })
      : t('Remove this content?');

  return (
    <div className="space-y-2 border-t border-border pt-3">
      <Label htmlFor={notesId}>{t('Note for the record (optional)')}</Label>
      <Textarea
        id={notesId}
        value={notes}
        maxLength={TEXT_LIMIT}
        onChange={(event) => setNotes(event.target.value)}
        disabled={busy}
        placeholder={t('Only admins see this. It is kept with the report.')}
      />
      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" variant="outline" onClick={() => submit('dismiss')} disabled={busy}>
          {ACTION_LABELS.dismiss}
        </Button>
        <Button type="button" size="sm" variant="outline" onClick={() => setPending('delete_item')} disabled={busy || !item || item.type === 'chat_message' || item.type === 'user'}>
          {ACTION_LABELS.delete_item}
        </Button>
        <Button type="button" size="sm" variant="destructive" className="h-auto min-h-8 whitespace-normal" onClick={() => setPending('suspend_owner')} disabled={busy || !owner}>
          {ACTION_LABELS.suspend_owner}
        </Button>
        <Button type="button" size="sm" variant="destructive" className="h-auto min-h-8 whitespace-normal" onClick={() => setPending('legal_hold_owner')} disabled={busy || !owner}>
          {ACTION_LABELS.legal_hold_owner}
        </Button>
      </div>

      <AlertDialog open={pending !== null} onOpenChange={(open) => { if (!open) setPending(null); }}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{title}</AlertDialogTitle>
            <AlertDialogDescription>{t('This cannot be undone from this page.')}</AlertDialogDescription>
          </AlertDialogHeader>
          <ul className="list-disc space-y-1 pl-5 text-sm">
            {consequences.map((line) => <li key={line}>{line}</li>)}
          </ul>
          {pending === 'suspend_owner' && (
            <div className="space-y-2">
              <Label htmlFor={reasonId}>{t('Reason shown to :name (optional)', { name })}</Label>
              <Textarea
                id={reasonId}
                rows={3}
                maxLength={TEXT_LIMIT}
                value={reasonForPerson}
                onChange={(event) => setReasonForPerson(event.target.value)}
              />
              <p className="text-xs text-muted-foreground">{t('They see this on their ban notice. Your note for the record is not shown to them.')}</p>
            </div>
          )}
          <AlertDialogFooter>
            <AlertDialogCancel>{t('Cancel')}</AlertDialogCancel>
            <Button type="button" variant="destructive" disabled={busy || pending === null} onClick={() => { if (pending) submit(pending); }}>
              {pending === 'suspend_owner' ? t('Suspend') : pending === 'legal_hold_owner' ? t('Place legal hold') : t('Remove')}
            </Button>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}
