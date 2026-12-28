import { formatLocale, t, tc } from '@/lib/i18n';

/**
 * Admin actions in the audit log (written by App\Services\Admin\AdminActivityLog).
 * Details are shown through this allowlist only: each event's known keys,
 * coerced to the type expected, never arbitrary metadata.
 */

export const ADMIN_EVENT_LABELS: Record<string, string> = {
  admin_account_approved: t('Account approved'),
  admin_account_updated: t('Account settings changed'),
  admin_account_banned: t('Account suspended'),
  admin_account_unbanned: t('Suspension lifted'),
  admin_legal_hold_placed: t('Legal hold placed'),
  admin_legal_hold_released: t('Legal hold released'),
  admin_restriction_added: t('Restriction added'),
  admin_restriction_lifted: t('Restriction lifted'),
  admin_appeal_upheld: t('Appeal reviewed, sanction kept'),
  admin_invites_issued: t('Invites given'),
  admin_invites_issued_to_all: t('Invites given to everyone'),
  admin_account_purged: t('Account permanently deleted'),
  admin_account_restored: t('Deleted account restored'),
  admin_refused_sign_in_lifted: t('Refused sign-in allowed again'),
  admin_event_access_changed: t('Event access changed'),
  admin_event_host_changed: t('Event host changed'),
  admin_guest_link_made: t('Event guest link made'),
  admin_guest_link_turned_off: t('Event guest link turned off'),
  admin_report_acted: t('Report acted on'),
  admin_content_restored: t('Deleted content restored'),
  admin_content_deleted: t('Content permanently deleted'),
  admin_static_page_saved: t('Page saved'),
  admin_default_pages_added: t('Default pages added'),
  admin_app_icon_changed: t('App icon or name changed'),
  admin_storage_default_changed: t('Default storage limit changed'),
  application_admin_changed: t('Administrator role changed'),
  invitation_admin_changed: t('Administrator choice on an invitation changed'),
  invitation_admin_declined: t('Invited person not made an administrator'),
  media_transcode_retried: t('Video sent to be encoded again'),
  media_derivative_rebuilt: t('Thumbnail or display copy rebuilt'),
};

const SETTING_LABELS: Record<string, string> = {
  is_disabled: t('Disabled'),
  name_locked: t('Name locked'),
  can_receive_invites: t('Can receive invites'),
  trusted_inviter: t('Trusted inviter'),
  library_enabled: t('Library'),
  event_uploads_auto_approved: t('Event uploads approved automatically'),
  share_links_enabled: t('Share links'),
  uploads_auto_approved: t('Uploads approved automatically'),
  storage_unlimited: t('Unlimited storage'),
  storage_limit_bytes: t('Storage limit'),
  id_verified: t('ID verified'),
  birth_date: t('Birth date'),
};

const REPORT_ACTIONS: Record<string, string> = {
  dismiss: t('Dismissed'),
  delete_item: t('Removed content'),
  suspend_owner: t('Removed content and suspended the account'),
  legal_hold_owner: t('Removed content and placed a legal hold'),
};

const ICON_CHANGES: Record<string, string> = {
  icon_uploaded: t('New icon uploaded'),
  icon_removed: t('Icon removed'),
  short_name: t('Short name changed'),
};

const CONTENT_TYPES: Record<string, string> = { media: t('Media'), stories: t('Story'), characters: t('Persona'), posts: t('Feed post') };

export interface DetailLine {
  label: string;
  value: string;
}

type Details = Record<string, unknown>;

function yesNo(value: unknown): string {
  return value === true ? t('Yes') : t('No');
}

function id(value: unknown): string | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0 ? `#${value}` : null;
}

function bytes(value: unknown, none: string): string {
  if (typeof value !== 'number' || !Number.isFinite(value) || value < 0) return none;
  const units = [t('bytes'), 'KiB', 'MiB', 'GiB', 'TiB'];
  let amount = value;
  let unit = 0;
  while (amount >= 1024 && unit < units.length - 1) {
    amount /= 1024;
    unit += 1;
  }
  return `${unit === 0 ? amount : amount.toFixed(amount < 10 ? 1 : 0)} ${units[unit]}`;
}

function text(value: unknown, allowed: Record<string, string>): string | null {
  return typeof value === 'string' ? allowed[value] ?? null : null;
}

function ulids(value: unknown): string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && /^[0-9A-HJKMNP-TV-Z]{26}$/i.test(item)) : [];
}

function settingChange(key: string, change: unknown): DetailLine | null {
  const label = SETTING_LABELS[key];
  if (!label) return null;
  if (key === 'birth_date') return { label, value: t('Changed') };
  if (typeof change !== 'object' || change === null || !('from' in change) || !('to' in change)) return null;
  if (key === 'storage_limit_bytes') {
    return { label, value: `${bytes(change.from, t('Site default'))} → ${bytes(change.to, t('Site default'))}` };
  }
  return { label, value: `${yesNo(change.from)} → ${yesNo(change.to)}` };
}

/** The lines to show for one admin event's details, in a fixed order. */
export function adminDetailLines(event: string, details: Details | null): DetailLine[] {
  if (details === null) return [];
  const lines: Array<DetailLine | null> = [];
  const push = (label: string, value: string | null): void => {
    if (value !== null) lines.push({ label, value });
  };

  switch (event) {
    case 'admin_account_updated': {
      const changes = details.changes;
      if (typeof changes === 'object' && changes !== null) {
        for (const [key, change] of Object.entries(changes)) lines.push(settingChange(key, change));
      }
      break;
    }
    case 'admin_account_banned':
      push(t('Content hidden'), yesNo(details.hides_content));
      push(t('Reason shown to the person'), yesNo(details.reason_shown));
      break;
    case 'admin_legal_hold_placed':
      if (details.already_on_hold === true) push(t('Already on hold'), t('Yes'));
      break;
    case 'admin_restriction_added':
    case 'admin_restriction_lifted':
      push(t('Capability'), typeof details.capability === 'string' ? details.capability : null);
      if (event === 'admin_restriction_added') {
        push(t('Expires'), typeof details.expires_at === 'string' ? new Date(details.expires_at).toLocaleString(formatLocale()) : t('Never'));
      }
      break;
    case 'admin_appeal_upheld': {
      const kept = [
        ...(details.suspended === true ? [t('Suspension')] : []),
        ...(Array.isArray(details.capabilities) ? details.capabilities.filter((item): item is string => typeof item === 'string').map((item) => t('Restriction: :item', { item })) : []),
      ];
      if (kept.length > 0) push(t('Kept'), kept.join(', '));
      push(t('Note added'), yesNo(details.note_added));
      break;
    }
    case 'admin_invites_issued':
      push(t('Invites'), typeof details.quantity === 'number' ? String(details.quantity) : null);
      push(t('Expire'), typeof details.expires_in_days === 'number' ? tc('In :count day|In :count days', details.expires_in_days) : t('Never'));
      push(t('At the identity provider'), yesNo(details.at_provider));
      break;
    case 'admin_invites_issued_to_all':
      push(t('Invites each'), typeof details.quantity === 'number' ? String(details.quantity) : null);
      push(t('People'), typeof details.recipients === 'number' ? String(details.recipients) : null);
      push(t('Expire'), typeof details.expires_in_days === 'number' ? tc('In :count day|In :count days', details.expires_in_days) : t('Never'));
      push(t('At the identity provider'), yesNo(details.at_provider));
      break;
    case 'admin_account_purged':
      push(t('Account'), id(details.purged_user_id));
      push(t('Sign-in refused'), yesNo(details.sign_in_refused));
      break;
    case 'admin_refused_sign_in_lifted':
      push(t('Deleted account'), id(details.purged_user_id));
      break;
    case 'admin_event_access_changed': {
      const added = ulids(details.added);
      const removed = ulids(details.removed);
      if (added.length > 0) push(t('Added to'), added.join(', '));
      if (removed.length > 0) push(t('Removed from'), removed.join(', '));
      break;
    }
    case 'admin_event_host_changed': {
      const added = ulids(details.added);
      const removed = ulids(details.removed);
      if (added.length > 0) push(t('Made host of'), added.join(', '));
      if (removed.length > 0) push(t('No longer host of'), removed.join(', '));
      break;
    }
    case 'admin_guest_link_made':
    case 'admin_guest_link_turned_off': {
      const [ulid] = ulids([details.event]);
      push(t('Event'), ulid ?? null);
      if (event === 'admin_guest_link_made') {
        push(t('Places'), typeof details.max_uses === 'number' ? String(details.max_uses) : null);
        push(t('Last day'), typeof details.last_day === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(details.last_day) ? details.last_day : null);
      }
      break;
    }
    case 'admin_report_acted':
      push(t('Abuse report'), id(details.report_id));
      push(t('Action'), text(details.action, REPORT_ACTIONS));
      if (details.action === 'suspend_owner') push(t('Reason shown to the person'), yesNo(details.reason_shown));
      break;
    case 'admin_content_restored':
    case 'admin_content_deleted': {
      const type = text(details.type, CONTENT_TYPES);
      const item = id(details.id);
      push(t('Content'), type !== null && item !== null ? `${type} ${item}` : null);
      push(t('Owner'), id(details.owner_user_id) ? t('User :owner_user_id', { owner_user_id: id(details.owner_user_id) }) : null);
      if (event === 'admin_content_deleted' && details.files_retained === true) push(t('Files'), t('Kept for saved copies'));
      break;
    }
    case 'admin_static_page_saved':
      push(t('Page'), typeof details.slug === 'string' ? `/${details.slug}` : null);
      push(t('Change'), details.created === true ? t('Created') : t('Edited'));
      if (Array.isArray(details.fields) && details.fields.length > 0) {
        push(t('Fields'), details.fields.filter((field): field is string => typeof field === 'string').join(', '));
      }
      break;
    case 'admin_default_pages_added': {
      const slugs = Array.isArray(details.slugs) ? details.slugs.filter((slug): slug is string => typeof slug === 'string' && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)) : [];
      if (slugs.length > 0) push(t('Pages'), slugs.map((slug) => `/${slug}`).join(', '));
      break;
    }
    case 'admin_app_icon_changed':
      push(t('Change'), text(details.change, ICON_CHANGES));
      break;
    case 'admin_storage_default_changed':
      push(t('Default storage limit'), `${bytes(details.from, t('Unlimited'))} → ${bytes(details.to, t('Unlimited'))}`);
      break;
  }

  return lines.filter((line): line is DetailLine => line !== null);
}
