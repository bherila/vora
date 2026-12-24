import type { AdminRestriction, AdminUser } from '@/admin/accounts/types';
import { formatStorageLimit } from '@/admin/StorageLimitDialog';
import { moduleEnabled } from '@/instance';

const TONES = {
  neutral: 'border-transparent bg-muted text-foreground',
  good: 'border-transparent bg-emerald-500/15 text-emerald-800 dark:text-emerald-300',
  waiting: 'border-transparent bg-amber-500/15 text-amber-800 dark:text-amber-300',
  warning: 'border-transparent bg-orange-500/15 text-orange-800 dark:text-orange-300',
  danger: 'border-transparent bg-destructive/15 text-destructive dark:text-red-300',
  admin: 'border-transparent bg-primary text-primary-foreground',
};

interface StatusPill {
  label: string;
  className: string;
}

export function activeRestrictions(user: AdminUser): AdminRestriction[] {
  return user.restrictions.filter((restriction) => restriction.active);
}

export function displayName(user: AdminUser): string {
  return user.display_name ?? user.name;
}

/** "Real name · email", dropping the real name when it repeats the display name. */
export function identityLine(user: AdminUser): string {
  return user.display_name && user.display_name !== user.name ? `${user.name} · ${user.email}` : user.email;
}

/** The one state an admin should read first; {@link userFlags} carries the rest. */
export function primaryStatus(user: AdminUser): StatusPill {
  if (user.is_deleted) return { label: 'Deleted', className: TONES.danger };
  if (user.is_banned) return { label: user.ban_hides_content ? 'Suspended (content hidden)' : 'Suspended', className: TONES.danger };
  if (user.is_disabled) return { label: 'Disabled', className: TONES.danger };
  if (!user.is_approved) return { label: 'Pending', className: TONES.waiting };
  if (user.is_deactivated) return { label: 'Deactivated', className: TONES.neutral };
  if (activeRestrictions(user).length > 0) return { label: 'Restricted', className: TONES.warning };
  if (user.is_admin) return { label: 'Admin', className: TONES.admin };
  return { label: 'Active', className: TONES.good };
}

export function storageLabel(user: AdminUser): string {
  if (user.storage_unlimited) return 'Unlimited override';
  if (user.storage_limit_bytes === null) return `Site default (${formatStorageLimit(user.effective_storage_limit_bytes)})`;
  return `Custom (${formatStorageLimit(user.storage_limit_bytes)})`;
}

/**
 * Departures from the defaults only. Site-default storage, a zero invite
 * balance and a verified email are what most accounts look like, so they stay
 * in the detail panel instead of earning a badge on every row.
 */
export function userFlags(user: AdminUser, libraryForAll: boolean): string[] {
  const flags: string[] = [];
  if (user.is_admin && primaryStatus(user).label !== 'Admin') flags.push('Admin');
  if (!user.email_verified) flags.push('Email unverified');
  for (const restriction of activeRestrictions(user)) flags.push(`Restricted: ${restriction.label}`);
  if (user.appeal_waiting) flags.push('Appeal pending');
  if (user.is_on_legal_hold) flags.push('Legal hold');
  if (user.id_verified) flags.push('ID/Age verified');
  if (user.uploads_auto_approved) flags.push('Uploads auto-approved');
  if (moduleEnabled('events') && user.event_uploads_auto_approved) flags.push('Event uploads auto-approved');
  if (moduleEnabled('galleries') && user.share_links_enabled) flags.push('Public share links allowed');
  if (user.name_locked) flags.push('Real name locked');
  if (user.trusted_inviter) flags.push('Trusted inviter');
  if (!user.can_receive_invites) flags.push('No invites');
  if (user.storage_unlimited || user.storage_limit_bytes !== null) flags.push(`Storage: ${storageLabel(user)}`);
  if (!libraryForAll && moduleEnabled('library') && user.library_enabled) flags.push('Library enabled');

  return flags;
}

export function formatDate(value: string | null): string {
  return value ? new Date(value).toLocaleDateString() : '—';
}
