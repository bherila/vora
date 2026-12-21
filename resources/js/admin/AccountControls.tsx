import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';

export type AccountChange = 'approve' | { event_uploads_auto_approved: boolean };

// Approval and review exemptions belong to Vora. Neither grants membership
// in an Event or changes the person's identity at the sign-in provider.
export async function applyAccountChange(id: number, change: AccountChange): Promise<void> {
  const url = `/api/admin/users/${id}`;
  if (change === 'approve') await fetchWrapper.post(`${url}/approve`, {});
  else await fetchWrapper.patch(url, change);
}

export function blockedMessage(reason: string | null): string | null {
  switch (reason) {
    case 'email_verification': return 'Waiting for email verification.';
    case 'minimum_age': return 'Does not meet the current age policy. Check account details in Admin → Users.';
    case 'verification_required': return 'Age confirmation is required in Admin → Users.';
    case 'account_unavailable': return 'This account is disabled, suspended or deactivated. Manage it in Admin → Users.';
    case null: return null;
    default: return 'This account is currently ineligible for approval.';
  }
}

interface ControlProps {
  busy: boolean;
  onChange: (change: AccountChange) => Promise<void>;
}

export function ApproveAccount({ busy, onChange, blocker, canApprove = true, name, row }: ControlProps & {
  blocker: string | null;
  canApprove?: boolean;
  name?: string;
  row?: boolean;
}) {
  return (
    <Button
      size="sm"
      aria-label={name ? `Approve ${name}` : undefined}
      disabled={busy || !canApprove || blocker !== null}
      title={blocker ?? undefined}
      data-test={row ? 'admin-users-approve' : undefined}
      onClick={(event) => {
        event.stopPropagation();
        void onChange('approve');
      }}
    >
      Approve
    </Button>
  );
}

export function EventUploadReview({ busy, onChange, name, exempt }: ControlProps & {
  name: string;
  exempt: boolean;
}) {
  return (
    <div className="space-y-1">
      <label className="flex items-start gap-2 text-sm">
        <input
          className="mt-1"
          type="checkbox"
          aria-label={`Skip upload review for ${name}`}
          checked={exempt}
          disabled={busy}
          onChange={(event) => void onChange({ event_uploads_auto_approved: event.target.checked })}
        />
        Publish future Event uploads without review
      </label>
      <p className="text-xs text-muted-foreground">
        Account approval and Event access are still required. This leaves other upload settings and previously approved items unchanged.
      </p>
    </div>
  );
}
