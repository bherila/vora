import { useState } from 'react';

import type { AdminUser, RestrictionCapability } from '@/admin/accounts/types';
import { todayDate } from '@/auth/age-policy';
import { DatePicker } from '@/components/date-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

/** The dialogs the detail panel opens for an account. */
export type AccountDialog = 'birthDate' | 'ban' | 'legalHold' | 'invites' | 'restriction' | 'storage' | 'delete';

interface AccountDialogProps {
  /** The account the dialog is open for, or null while it is closed. */
  user: AdminUser | null;
  /** The account a change is being saved for. */
  busyId: number | null;
  onClose: () => void;
}

/** Fills the form each time the dialog opens, and leaves it alone while it is open. */
function useOnOpen(user: AdminUser | null, fill: (user: AdminUser) => void): void {
  const [shown, setShown] = useState<AdminUser | null>(null);
  if (shown === user) return;
  setShown(user);
  if (user !== null) fill(user);
}

interface BirthDateDialogProps extends AccountDialogProps {
  onSave: (user: AdminUser, birthDate: string) => void;
}

/** Changing the date clears an earlier age verification. */
export function BirthDateDialog({ user, busyId, onClose, onSave }: BirthDateDialogProps) {
  const [value, setValue] = useState('');
  useOnOpen(user, (account) => {
    setValue(account.birth_date ?? '');
  });

  return (
    <Dialog open={user !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('Edit Birth Date')}</DialogTitle>
          <DialogDescription>
            {tx('Update the date of birth for :value. Record the correct calendar date. Changing it clears prior age verification and may restrict access under the current age policy.', { value: <strong>{user?.name}</strong> })}
          </DialogDescription>
        </DialogHeader>
        <DatePicker
          id="admin-user-birth-date"
          value={value}
          max={todayDate()}
          onChange={setValue}
          placeholder={t('Select birth date')}
        />
        <DialogFooter>
          <Button
            variant="outline"
            onClick={onClose}
          >
            {t('Cancel')}
          </Button>
          <Button
            onClick={() => { if (user && value) onSave(user, value); }}
            disabled={!value || busyId === user?.id}
            data-test="admin-users-birth-date-save"
          >
            {t('Save')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

interface BanDialogProps extends AccountDialogProps {
  onSave: (user: AdminUser, values: { reason: string; hidesContent: boolean }) => void;
}

/** A ban, called a suspension on admin pages. */
export function BanDialog({ user, busyId, onClose, onSave }: BanDialogProps) {
  const [reason, setReason] = useState('');
  const [hidesContent, setHidesContent] = useState(false);
  useOnOpen(user, (account) => {
    setReason(account.ban_reason ?? '');
    setHidesContent(account.ban_hides_content);
  });

  return (
    <Dialog open={user !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('Suspend user')}</DialogTitle>
          <DialogDescription>
            {tx('Suspend :value. They can still log in but can only appeal, deactivate, or delete their account.', { value: <strong>{user?.display_name ?? user?.name}</strong> })}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <div className="space-y-2">
            <Label htmlFor="ban-reason">{t('Reason (shown to the user)')}</Label>
            <Textarea id="ban-reason" rows={4} value={reason} onChange={(e) => setReason(e.target.value)} />
          </div>
          <label className="flex items-center gap-2 text-sm">
            <Checkbox checked={hidesContent} onCheckedChange={(checked) => setHidesContent(checked === true)} />
            {t('Also hide this user\'s content from others (uncheck to memorialize)')}
          </label>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t('Cancel')}</Button>
          <Button
            variant="destructive"
            onClick={() => { if (user) onSave(user, { reason, hidesContent }); }}
            disabled={busyId === user?.id}
            data-test="admin-users-ban-confirm"
          >
            {t('Suspend')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

interface LegalHoldDialogProps extends AccountDialogProps {
  onSave: (user: AdminUser, note: string) => void;
}

/** Placing a hold; lifting one needs no dialog. */
export function LegalHoldDialog({ user, busyId, onClose, onSave }: LegalHoldDialogProps) {
  const [note, setNote] = useState('');
  useOnOpen(user, (account) => {
    setNote(account.legal_hold_note ?? '');
  });

  return (
    <Dialog open={user !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('Place legal hold')}</DialogTitle>
          <DialogDescription>
            {tx('Prevent :value from deleting their account. This is admin-only and not shown to the user unless they try to delete.', { value: <strong>{user?.display_name ?? user?.name}</strong> })}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-2">
          <Label htmlFor="legal-hold-note">{t('Internal note (optional)')}</Label>
          <Textarea
            id="legal-hold-note"
            rows={3}
            value={note}
            onChange={(e) => setNote(e.target.value)}
          />
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t('Cancel')}</Button>
          <Button
            onClick={() => { if (user) onSave(user, note); }}
            disabled={busyId === user?.id}
            data-test="admin-users-legal-hold-confirm"
          >
            {t('Place hold')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

interface IssueInvitesDialogProps extends AccountDialogProps {
  onSave: (user: AdminUser, values: { quantity: string; expiryDays: string }) => void;
}

/** Adds invites to one account. */
export function IssueInvitesDialog({ user, busyId, onClose, onSave }: IssueInvitesDialogProps) {
  const [quantity, setQuantity] = useState('1');
  const [expiryDays, setExpiryDays] = useState('');
  useOnOpen(user, () => {
    setQuantity('1');
    setExpiryDays('');
  });

  return (
    <Dialog open={user !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('Issue invites')}</DialogTitle>
          <DialogDescription>
            {tx('Add invites to :value\'s balance. Unused invites expire after the number of days you set (leave blank for no expiry).', { value: <strong>{user?.display_name ?? user?.name}</strong> })}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <div className="space-y-2">
            <Label htmlFor="issue-quantity">{t('Quantity')}</Label>
            <Input
              id="issue-quantity"
              type="number"
              min={1}
              value={quantity}
              onChange={(e) => setQuantity(e.target.value)}
            />
          </div>
          <div className="space-y-2">
            <Label htmlFor="issue-expiry">{t('Expires in (days)')}</Label>
            <Input
              id="issue-expiry"
              type="number"
              min={1}
              placeholder={t('No expiry')}
              value={expiryDays}
              onChange={(e) => setExpiryDays(e.target.value)}
            />
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t('Cancel')}</Button>
          <Button
            onClick={() => { if (user) onSave(user, { quantity, expiryDays }); }}
            disabled={busyId === user?.id || Number(quantity) < 1}
            data-test="admin-users-issue-confirm"
          >
            {t('Issue')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

interface RestrictionDialogProps extends AccountDialogProps {
  onSave: (user: AdminUser, values: { capability: RestrictionCapability; reason: string; expiry: string }) => void;
}

/** Withdraws one capability without removing the account. */
export function RestrictionDialog({ user, busyId, onClose, onSave }: RestrictionDialogProps) {
  const [capability, setCapability] = useState<RestrictionCapability>('media.upload');
  const [reason, setReason] = useState('');
  const [expiry, setExpiry] = useState('');
  useOnOpen(user, () => {
    setCapability('media.upload');
    setReason('');
    setExpiry('');
  });

  return (
    <Dialog open={user !== null} onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('Restrict capability')}</DialogTitle>
          <DialogDescription>
            {tx('Restrict a single capability for :value. The reason and expiry are shown to the user.', { value: <strong>{user?.display_name ?? user?.name}</strong> })}
          </DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <div className="space-y-2">
            <Label htmlFor="restriction-capability">{t('Capability')}</Label>
            <select
              id="restriction-capability"
              className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
              value={capability}
              onChange={(event) => setCapability(event.target.value as RestrictionCapability)}
            >
              <option value="media.upload">{t('Media uploads')}</option>
              <option value="media.view">{t('Media viewing')}</option>
              <option value="comment.create">{t('Commenting')}</option>
            </select>
          </div>
          <div className="space-y-2">
            <Label htmlFor="restriction-reason">{t('Reason (shown to the user)')}</Label>
            <Textarea id="restriction-reason" rows={4} value={reason} onChange={(event) => setReason(event.target.value)} />
          </div>
          <div className="space-y-2">
            <Label htmlFor="restriction-expiry">{t('Expires at (optional)')}</Label>
            <Input id="restriction-expiry" type="datetime-local" value={expiry} onChange={(event) => setExpiry(event.target.value)} />
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t('Cancel')}</Button>
          <Button
            variant="destructive"
            onClick={() => { if (user) onSave(user, { capability, reason, expiry }); }}
            disabled={busyId === user?.id}
            data-test="admin-users-restrict-confirm"
          >
            {t('Apply restriction')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
