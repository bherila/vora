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

function formatTime(value: string | null): string {
  return value === null ? 'at an unknown time' : new Date(value).toLocaleString();
}

/** Appeals that were cleared or replaced while the account was on legal hold. */
export function HeldAppeals({ appeals }: HeldAppealsProps) {
  if (appeals.length === 0) return null;

  return (
    <section aria-label="Kept for the legal hold" className="space-y-2 rounded-lg border p-3 text-sm">
      <p className="font-medium">Earlier appeals, kept for the legal hold</p>
      <ul className="space-y-3">
        {appeals.map((appeal) => (
          <li key={appeal.id} className="space-y-1">
            <p className="whitespace-pre-wrap break-words">{appeal.message}</p>
            <p className="text-xs text-muted-foreground">
              Sent {formatTime(appeal.sent_at)}. {appeal.reviewed_at === null
                ? 'Not reviewed.'
                : `Reviewed ${formatTime(appeal.reviewed_at)}${appeal.reviewed_by ? ` by ${appeal.reviewed_by}` : ''}.`}
            </p>
            {appeal.review_note && <p className="whitespace-pre-wrap break-words"><span className="font-medium">Admin note:</span> {appeal.review_note}</p>}
          </li>
        ))}
      </ul>
      <p className="text-xs text-muted-foreground">Only admins see these. They are deleted when the hold is lifted.</p>
    </section>
  );
}
