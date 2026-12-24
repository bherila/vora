/**
 * Admin actions in the audit log (written by App\Services\Admin\AdminActivityLog).
 * Details are shown through this allowlist only: each event's known keys,
 * coerced to the type expected, never arbitrary metadata.
 */

export const ADMIN_EVENT_LABELS: Record<string, string> = {
  admin_account_approved: 'Account approved',
  admin_account_updated: 'Account settings changed',
  admin_account_banned: 'Account suspended',
  admin_account_unbanned: 'Suspension lifted',
  admin_legal_hold_placed: 'Legal hold placed',
  admin_legal_hold_released: 'Legal hold released',
  admin_restriction_added: 'Restriction added',
  admin_restriction_lifted: 'Restriction lifted',
  admin_appeal_upheld: 'Appeal reviewed, sanction kept',
  admin_invites_issued: 'Invites given',
  admin_invites_issued_to_all: 'Invites given to everyone',
  admin_account_purged: 'Account permanently deleted',
  admin_account_restored: 'Deleted account restored',
  admin_refused_sign_in_lifted: 'Refused sign-in allowed again',
  admin_event_access_changed: 'Event access changed',
  admin_report_acted: 'Report acted on',
  admin_content_restored: 'Deleted content restored',
  admin_content_deleted: 'Content permanently deleted',
  admin_static_page_saved: 'Page saved',
  admin_default_pages_added: 'Default pages added',
  admin_app_icon_changed: 'App icon or name changed',
  admin_storage_default_changed: 'Default storage limit changed',
  application_admin_changed: 'Administrator role changed',
  media_derivative_rebuilt: 'Thumbnail or display copy rebuilt',
};

const SETTING_LABELS: Record<string, string> = {
  is_disabled: 'Disabled',
  name_locked: 'Name locked',
  can_receive_invites: 'Can receive invites',
  trusted_inviter: 'Trusted inviter',
  library_enabled: 'Library',
  event_uploads_auto_approved: 'Event uploads approved automatically',
  share_links_enabled: 'Share links',
  uploads_auto_approved: 'Uploads approved automatically',
  storage_unlimited: 'Unlimited storage',
  storage_limit_bytes: 'Storage limit',
  id_verified: 'ID verified',
  birth_date: 'Birth date',
};

const REPORT_ACTIONS: Record<string, string> = {
  dismiss: 'Dismissed',
  delete_item: 'Removed content',
  suspend_owner: 'Removed content and suspended the account',
  legal_hold_owner: 'Removed content and placed a legal hold',
};

const ICON_CHANGES: Record<string, string> = {
  icon_uploaded: 'New icon uploaded',
  icon_removed: 'Icon removed',
  short_name: 'Short name changed',
};

const CONTENT_TYPES: Record<string, string> = { media: 'Media', stories: 'Story', characters: 'Persona', posts: 'Post' };

export interface DetailLine {
  label: string;
  value: string;
}

type Details = Record<string, unknown>;

function yesNo(value: unknown): string {
  return value === true ? 'Yes' : 'No';
}

function id(value: unknown): string | null {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0 ? `#${value}` : null;
}

function bytes(value: unknown, none: string): string {
  if (typeof value !== 'number' || !Number.isFinite(value) || value < 0) return none;
  const units = ['bytes', 'KiB', 'MiB', 'GiB', 'TiB'];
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
  if (key === 'birth_date') return { label, value: 'Changed' };
  if (typeof change !== 'object' || change === null || !('from' in change) || !('to' in change)) return null;
  if (key === 'storage_limit_bytes') {
    return { label, value: `${bytes(change.from, 'Site default')} → ${bytes(change.to, 'Site default')}` };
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
      push('Content hidden', yesNo(details.hides_content));
      push('Reason shown to the person', yesNo(details.reason_shown));
      break;
    case 'admin_legal_hold_placed':
      if (details.already_on_hold === true) push('Already on hold', 'Yes');
      break;
    case 'admin_restriction_added':
    case 'admin_restriction_lifted':
      push('Capability', typeof details.capability === 'string' ? details.capability : null);
      if (event === 'admin_restriction_added') {
        push('Expires', typeof details.expires_at === 'string' ? new Date(details.expires_at).toLocaleString() : 'Never');
      }
      break;
    case 'admin_appeal_upheld': {
      const kept = [
        ...(details.suspended === true ? ['Suspension'] : []),
        ...(Array.isArray(details.capabilities) ? details.capabilities.filter((item): item is string => typeof item === 'string').map((item) => `Restriction: ${item}`) : []),
      ];
      if (kept.length > 0) push('Kept', kept.join(', '));
      push('Note added', yesNo(details.note_added));
      break;
    }
    case 'admin_invites_issued':
      push('Invites', typeof details.quantity === 'number' ? String(details.quantity) : null);
      push('Expire', typeof details.expires_in_days === 'number' ? `In ${details.expires_in_days} days` : 'Never');
      push('At the identity provider', yesNo(details.at_provider));
      break;
    case 'admin_invites_issued_to_all':
      push('Invites each', typeof details.quantity === 'number' ? String(details.quantity) : null);
      push('People', typeof details.recipients === 'number' ? String(details.recipients) : null);
      push('Expire', typeof details.expires_in_days === 'number' ? `In ${details.expires_in_days} days` : 'Never');
      push('At the identity provider', yesNo(details.at_provider));
      break;
    case 'admin_account_purged':
      push('Account', id(details.purged_user_id));
      push('Sign-in refused', yesNo(details.sign_in_refused));
      break;
    case 'admin_refused_sign_in_lifted':
      push('Deleted account', id(details.purged_user_id));
      break;
    case 'admin_event_access_changed': {
      const added = ulids(details.added);
      const removed = ulids(details.removed);
      if (added.length > 0) push('Added to', added.join(', '));
      if (removed.length > 0) push('Removed from', removed.join(', '));
      break;
    }
    case 'admin_report_acted':
      push('Report', id(details.report_id));
      push('Action', text(details.action, REPORT_ACTIONS));
      if (details.action === 'suspend_owner') push('Reason shown to the person', yesNo(details.reason_shown));
      break;
    case 'admin_content_restored':
    case 'admin_content_deleted': {
      const type = text(details.type, CONTENT_TYPES);
      const item = id(details.id);
      push('Content', type !== null && item !== null ? `${type} ${item}` : null);
      push('Owner', id(details.owner_user_id) ? `User ${id(details.owner_user_id)}` : null);
      if (event === 'admin_content_deleted' && details.files_retained === true) push('Files', 'Kept for saved copies');
      break;
    }
    case 'admin_static_page_saved':
      push('Page', typeof details.slug === 'string' ? `/${details.slug}` : null);
      push('Change', details.created === true ? 'Created' : 'Edited');
      if (Array.isArray(details.fields) && details.fields.length > 0) {
        push('Fields', details.fields.filter((field): field is string => typeof field === 'string').join(', '));
      }
      break;
    case 'admin_default_pages_added': {
      const slugs = Array.isArray(details.slugs) ? details.slugs.filter((slug): slug is string => typeof slug === 'string' && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)) : [];
      if (slugs.length > 0) push('Pages', slugs.map((slug) => `/${slug}`).join(', '));
      break;
    }
    case 'admin_app_icon_changed':
      push('Change', text(details.change, ICON_CHANGES));
      break;
    case 'admin_storage_default_changed':
      push('Default storage limit', `${bytes(details.from, 'Unlimited')} → ${bytes(details.to, 'Unlimited')}`);
      break;
  }

  return lines.filter((line): line is DetailLine => line !== null);
}
