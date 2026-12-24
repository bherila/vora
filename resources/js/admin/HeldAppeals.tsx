import { formatLocale, t } from '@/lib/i18n';

export interface HeldAppeal {
  id: number;
  message: string | null;
  sent_at: string | null;
  reviewed_at: string | null;
  reviewed_by: string | null;
  review_note: string | null;
}

interface HeldAppealsProps {
  appeals: HeldAppeal[];
}

function formatTime(value: string): string {
  return new Date(value).toLocaleString(formatLocale());
}

function reviewLine(appeal: HeldAppeal): string {
  if (appeal.reviewed_at === null) return t('Not reviewed.');
  const reviewed_at = formatTime(appeal.reviewed_at);

  return appeal.reviewed_by
    ? t('Reviewed :reviewed_at by :reviewed_by.', { reviewed_at, reviewed_by: appeal.reviewed_by })
    : t('Reviewed :reviewed_at.', { reviewed_at });
}

/** Appeals that were cleared or replaced while the account was on legal hold. */
export function HeldAppeals({ appeals }: HeldAppealsProps) {
  if (appeals.length === 0) return null;

  return (
    <section aria-label={t('Kept for the legal hold')} className="space-y-2 rounded-lg border p-3 text-sm">
      <p className="font-medium">{t('Earlier appeals, kept for the legal hold')}</p>
      <ul className="space-y-3">
        {appeals.map((appeal) => (
          <li key={appeal.id} className="space-y-1">
            <p className="whitespace-pre-wrap break-words">{appeal.message}</p>
            <p className="text-xs text-muted-foreground">
              {appeal.sent_at === null ? t('Sent at an unknown time.') : t('Sent :sent_at.', { sent_at: formatTime(appeal.sent_at) })}{' '}{reviewLine(appeal)}
            </p>
            {appeal.review_note && <p className="whitespace-pre-wrap break-words"><span className="font-medium">{t('Admin note:')}</span> {appeal.review_note}</p>}
          </li>
        ))}
      </ul>
      <p className="text-xs text-muted-foreground">{t('Only admins see these. They are deleted when the hold is lifted.')}</p>
    </section>
  );
}
