import { useState } from 'react';

import { type AccountChange, applyAccountChange } from '@/admin/AccountControls';
import type { AdminRestriction, AdminUser, RestrictionCapability } from '@/admin/accounts/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

function getCsrfToken() {
  return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

export async function patchUser(id: number, body: Record<string, unknown>) {
  const response = await fetch(`/api/admin/users/${id}`, {
    method: 'PATCH',
    headers: {
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': getCsrfToken(),
    },
    credentials: 'include',
    body: JSON.stringify(body),
  });
  if (!response.ok) {
    const data = await response.json().catch(() => ({})) as { message?: string };
    throw new Error(data.message ?? t('Request failed'));
  }
  return response.json() as Promise<{ success: boolean; data: AdminUser }>;
}

interface AccountActionsOptions {
  /** The account an action is about stays selected, wherever the list moves it. */
  onSelect: (id: number) => void;
  onError: (message: string) => void;
  reload: () => Promise<boolean>;
}

/** Every change the Users page makes to one account. One runs at a time; `busyId` names its account. */
export function useAccountActions({ onSelect, onError, reload }: AccountActionsOptions) {
  const [busyId, setBusyId] = useState<number | null>(null);

  // `detailed` clears the last error first and shows a thrown Error's own message.
  const perform = async (id: number, work: () => Promise<unknown>, fallback: string, detailed = false): Promise<void> => {
    onSelect(id);
    setBusyId(id);
    if (detailed) onError('');
    try {
      await work();
      await reload();
    } catch (error) {
      onError(typeof error === 'string' ? error : detailed && error instanceof Error ? error.message : fallback);
    } finally {
      setBusyId(null);
    }
  };
  const patch = (user: AdminUser, body: Record<string, unknown>, fallback = t('Failed to update user.'), detailed = false): Promise<void> =>
    perform(user.id, () => patchUser(user.id, body), fallback, detailed);
  const url = (user: AdminUser): string => `/api/admin/users/${user.id}`;

  return {
    busyId,
    change: (user: AdminUser, change: AccountChange) => perform(user.id, () => applyAccountChange(user.id, change), t('Failed to update user.'), true),
    toggleAdmin: (user: AdminUser) => patch(user, { is_admin: !user.is_admin }),
    toggleDisabled: (user: AdminUser) => patch(user, { is_disabled: !user.is_disabled }),
    toggleNameLock: (user: AdminUser) => patch(user, { name_locked: !user.name_locked }),
    toggleLibrary: (user: AdminUser) => patch(user, { library_enabled: !user.library_enabled }, t('Failed to update Library access.')),
    toggleShareLinks: (user: AdminUser) => patch(user, { share_links_enabled: !user.share_links_enabled }, t('Failed to update public share links.'), true),
    toggleUploadApproval: (user: AdminUser) => patch(user, { uploads_auto_approved: !user.uploads_auto_approved }, t('Failed to update upload review.'), true),
    toggleIdVerification: (user: AdminUser) => patch(user, { id_verified: !user.id_verified }),
    toggleTrustedInviter: (user: AdminUser) => patch(user, { trusted_inviter: !user.trusted_inviter }),
    toggleCanReceiveInvites: (user: AdminUser) => patch(user, { can_receive_invites: !user.can_receive_invites }),
    unban: (user: AdminUser) => perform(user.id, () => fetchWrapper.post(`${url(user)}/unban`, {}), t('Failed to lift the suspension.')),
    restore: (user: AdminUser) => perform(user.id, () => fetchWrapper.post(`${url(user)}/restore`, {}), t('Failed to restore user.')),
    liftRestriction: (user: AdminUser, restriction: AdminRestriction) =>
      perform(user.id, () => fetchWrapper.delete(`${url(user)}/restrictions/${restriction.id}`, {}), t('Failed to lift restriction.')),
    remove: (user: AdminUser, onRemoved: () => void) => perform(user.id, async () => {
      await fetchWrapper.delete(url(user), {});
      onRemoved();
    }, t('Failed to delete user.')),
    // Each dialog closes once its change is saved, before the list reloads; a failure leaves it open.
    saveBirthDate: (user: AdminUser, birthDate: string, onSaved: () => void) => perform(user.id, async () => {
      await patchUser(user.id, { birth_date: birthDate });
      onSaved();
    }, t('Failed to update birth date.')),
    ban: (user: AdminUser, values: { reason: string; hidesContent: boolean }, onSaved: () => void) => perform(user.id, async () => {
      await fetchWrapper.post(`${url(user)}/ban`, { reason: values.reason.trim() || null, hide_content: values.hidesContent });
      onSaved();
    }, t('Failed to suspend user.')),
    placeLegalHold: (user: AdminUser, note: string, onSaved: () => void) => perform(user.id, async () => {
      await fetchWrapper.post(`${url(user)}/legal-hold`, { on_hold: true, note: note.trim() || null });
      onSaved();
    }, t('Failed to update legal hold.')),
    releaseLegalHold: async (user: AdminUser) => {
      if (user.held_appeals.length > 0 && !window.confirm(t('Lift the legal hold? The earlier appeals kept for it will be deleted. This cannot be undone.'))) return;
      await perform(user.id, () => fetchWrapper.post(`${url(user)}/legal-hold`, { on_hold: false, note: null }), t('Failed to update legal hold.'));
    },
    issueInvites: (user: AdminUser, values: { quantity: string; expiryDays: string }, onSaved: () => void) => perform(user.id, async () => {
      await fetchWrapper.post(`${url(user)}/invites`, {
        quantity: Number(values.quantity),
        expires_in_days: values.expiryDays.trim() === '' ? null : Number(values.expiryDays),
      });
      onSaved();
    }, t('Failed to issue invites.')),
    restrict: (user: AdminUser, values: { capability: RestrictionCapability; reason: string; expiry: string }, onSaved: () => void) => perform(user.id, async () => {
      await fetchWrapper.post(`${url(user)}/restrictions`, {
        capability: values.capability,
        reason: values.reason.trim() || null,
        expires_at: values.expiry || null,
      });
      onSaved();
    }, t('Failed to restrict user.')),
  };
}

export type AccountActions = ReturnType<typeof useAccountActions>;
