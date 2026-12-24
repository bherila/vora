import { type AccountChange, ApproveAccount, blockedMessage } from '@/admin/AccountControls';
import { displayName, formatDate, identityLine, primaryStatus, userFlags } from '@/admin/accounts/status';
import type { AdminUser } from '@/admin/accounts/types';
import { Avatar } from '@/components/avatar';
import { Badge } from '@/components/ui/badge';
import { t } from '@/lib/i18n';

const ROW_FLAG_LIMIT = 2;

interface AccountTableProps {
  users: AdminUser[];
  selectedId: number | null;
  libraryForAll: boolean;
  busy: boolean;
  onSelect: (id: number) => void;
  onChange: (user: AdminUser, change: AccountChange) => Promise<void>;
}

export function AccountTable({ users, selectedId, libraryForAll, busy, onSelect, onChange }: AccountTableProps) {
  return (
    <div className="relative min-w-0 overflow-x-auto rounded-xl border">
      <table className="w-full text-sm">
        <caption className="sr-only">{t('Users')}</caption>
        <thead className="border-b text-left text-xs uppercase tracking-wide text-muted-foreground">
          <tr>
            <th scope="col" className="min-w-52 px-4 py-2.5 font-medium">{t('User')}</th>
            <th scope="col" className="px-4 py-2.5 font-medium">{t('Status')}</th>
            <th scope="col" className="hidden px-4 py-2.5 font-medium sm:table-cell">{t('Joined')}</th>
            <th scope="col" className="px-4 py-2.5"><span className="sr-only">{t('Quick actions')}</span></th>
          </tr>
        </thead>
        <tbody>
          {users.length === 0 && (
            <tr>
              <td colSpan={4} className="px-4 py-8 text-center text-muted-foreground">{t('No users match.')}</td>
            </tr>
          )}
          {users.map((user) => {
            const status = primaryStatus(user);
            const flags = userFlags(user, libraryForAll);
            const isSelected = selectedId === user.id;

            return (
              <tr
                key={user.id}
                id={`user-${user.id}`}
                data-selected={isSelected || undefined}
                onClick={() => onSelect(user.id)}
                className={`cursor-pointer border-b last:border-b-0 ${isSelected ? 'bg-muted/60 shadow-[inset_3px_0_0_hsl(var(--primary))]' : 'hover:bg-muted/30'}`}
              >
                <td className="max-w-0 px-4 py-3">
                  <div className="flex min-w-0 items-center gap-3">
                    <Avatar name={displayName(user)} src={null} sizeClassName="h-9 w-9" />
                    <div className="min-w-0">
                      <button
                        type="button"
                        aria-pressed={isSelected}
                        className="block max-w-full truncate text-left font-medium hover:underline"
                        onClick={(event) => {
                          event.stopPropagation();
                          onSelect(user.id);
                        }}
                      >
                        {displayName(user)}
                      </button>
                      <p className="truncate text-xs text-muted-foreground">{identityLine(user)}</p>
                    </div>
                  </div>
                </td>
                <td className="px-4 py-3">
                  <div className="flex flex-wrap items-center gap-1">
                    <Badge className={status.className}>{status.label}</Badge>
                    {flags.slice(0, ROW_FLAG_LIMIT).map((flag) => <Badge key={flag} variant="outline">{flag}</Badge>)}
                    {flags.length > ROW_FLAG_LIMIT && (
                      <span className="text-xs text-muted-foreground">{t('+:number more', { number: flags.length - ROW_FLAG_LIMIT })}</span>
                    )}
                  </div>
                </td>
                <td className="hidden whitespace-nowrap px-4 py-3 text-muted-foreground sm:table-cell">{formatDate(user.created_at)}</td>
                <td className="px-4 py-3 text-right">
                  {!user.is_deleted && !user.is_approved && (
                    <ApproveAccount row busy={busy} blocker={blockedMessage(user.approval_blocker)} onChange={(change) => onChange(user, change)} />
                  )}
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}
