import { type FormEvent, useId, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatNumber, t } from '@/lib/i18n';
import { formatBytes } from '@/media/types';

export interface StorageLimitUpdate {
  storage_limit_bytes: number | null;
  storage_unlimited: boolean;
}

interface StorageLimitDialogProps {
  userName: string;
  limitBytes: number | null;
  unlimitedOverride: boolean;
  defaultLimitBytes: number | null;
  siteDefault?: boolean;
  onSave: (value: StorageLimitUpdate) => Promise<void>;
  onClose: () => void;
}

type StorageLimitMode = 'default' | 'custom' | 'unlimited';
const GIB = 1024 ** 3;

export function formatStorageLimit(bytes: number | null): string {
  return bytes === null ? t('Unlimited') : bytes >= GIB ? t(':size GiB', { size: formatNumber(bytes / GIB) }) : formatBytes(bytes);
}

export function StorageLimitDialog({ userName, limitBytes, unlimitedOverride, defaultLimitBytes, siteDefault = false, onSave, onClose }: StorageLimitDialogProps) {
  const [mode, setMode] = useState<StorageLimitMode>(() => siteDefault
    ? limitBytes === null ? 'unlimited' : 'custom'
    : unlimitedOverride ? 'unlimited' : limitBytes === null ? 'default' : 'custom');
  const [amount, setAmount] = useState(limitBytes === null ? '' : String(limitBytes / GIB));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const allowanceId = useId();
  const amountId = useId();

  const submit = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    const bytes = mode === 'custom' ? Math.round(Number(amount) * GIB) : null;
    if (mode === 'custom' && (amount.trim() === '' || Number(amount) < 0 || bytes === null || !Number.isSafeInteger(bytes) || bytes < 0)) {
      setError(t('Enter a non-negative storage limit, or choose another allowance.'));
      return;
    }
    setBusy(true);
    setError('');
    try {
      await onSave({ storage_limit_bytes: bytes, storage_unlimited: mode === 'unlimited' });
      onClose();
    } catch (error) {
      setError(error instanceof Error ? error.message : typeof error === 'string' ? error : t('Could not update the storage limit.'));
    } finally {
      setBusy(false);
    }
  };

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{siteDefault ? t('Site default storage limit') : t('Storage limit for :user_name', { user_name: userName })}</DialogTitle>
        <DialogDescription>{siteDefault ? t('Set the allowance for accounts using the site default, including new accounts. Custom limits and Unlimited overrides keep their settings.') : t('Choose the site default, a custom account limit, or an explicit Unlimited override.')}{' '}{t('Active uploads and saved originals count toward the allowance. Pending uploads reserve space. Deleted files held for retention are excluded.')}</DialogDescription>
      </DialogHeader>
      <form onSubmit={(event) => void submit(event)} className="grid gap-4">
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        <div className="grid gap-2">
          <Label htmlFor={allowanceId}>{t('Storage allowance')}</Label>
          <select id={allowanceId} className="w-full rounded-md border bg-background px-3 py-2 text-sm" value={mode} onChange={(event) => setMode(event.target.value as StorageLimitMode)} disabled={busy}>
            {!siteDefault && <option value="default">{t('Use site default (:default_limit_bytes)', { default_limit_bytes: formatStorageLimit(defaultLimitBytes) })}</option>}
            <option value="custom">{t('Custom limit')}</option>
            <option value="unlimited">{siteDefault ? t('Unlimited') : t('Unlimited override')}</option>
          </select>
          {!siteDefault && mode === 'default' && <p className="text-xs text-muted-foreground">{t('This account follows future changes to the site default.')}</p>}
        </div>
        <div className="grid gap-2">
          <Label htmlFor={amountId}>{t('Limit (GiB)')}</Label>
          <Input id={amountId} type="number" min="0" step="any" value={amount} onChange={(event) => setAmount(event.target.value)} disabled={busy || mode !== 'custom'} />
          <p className="text-xs text-muted-foreground">{t('1 GiB = 1,073,741,824 bytes. A limit of 0 prevents new media storage. Reducing a limit keeps existing content available. Library access is enabled separately.')}</p>
        </div>
        <DialogFooter><Button type="button" variant="outline" disabled={busy} onClick={onClose}>{t('Cancel')}</Button><Button type="submit" disabled={busy}>{busy ? t('Saving…') : siteDefault ? t('Save site default') : t('Save storage limit')}</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>;
}
