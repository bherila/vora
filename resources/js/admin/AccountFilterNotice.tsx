import { accountHref } from '@/admin/url-filters';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

export interface FilteredAccount {
  id: number;
  name: string;
}

interface AccountFilterNoticeProps {
  /** What the list shows, up to the name: "Reports about". */
  label: string;
  id: number;
  /** From the server; null while it loads, or when the account is gone. */
  account: FilteredAccount | null;
  onClear: () => void;
}

/** Says that an admin list is narrowed to one account, and links back to it. */
export function AccountFilterNotice({ label, id, account, onClear }: AccountFilterNoticeProps) {
  return (
    <p className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md border bg-muted/40 px-3 py-2 text-sm">
      <span className="min-w-0 break-words">
        {label} <a className="font-medium underline underline-offset-4" href={accountHref(id)}>{account?.id === id ? account.name : t('User #:id', { id })}</a>
      </span>
      <Button type="button" variant="outline" size="sm" onClick={onClear}>{t('Show everyone’s')}</Button>
    </p>
  );
}
