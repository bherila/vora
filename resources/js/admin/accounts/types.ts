import type { AppealedAccount } from '@/admin/AppealReview';
import type { HeldAppeal } from '@/admin/HeldAppeals';
import { t } from '@/lib/i18n';
import type { PageMeta } from '@/media/types';

export interface AdminUser extends AppealedAccount {
  id: number;
  name: string;
  display_name: string | null;
  birth_date: string | null;
  email: string;
  identity: AdminIdentity;
  is_admin: boolean;
  is_disabled: boolean;
  is_deactivated: boolean;
  is_deleted: boolean;
  is_approved: boolean;
  id_verified: boolean;
  birth_date_verified: boolean;
  email_verified: boolean;
  approval_blocker: string | null;
  name_locked: boolean;
  id_verified_at: string | null;
  approved_at: string | null;
  last_login_at: string | null;
  created_at: string;
  invite_balance: number;
  can_receive_invites: boolean;
  trusted_inviter: boolean;
  library_enabled: boolean;
  event_uploads_auto_approved: boolean;
  share_links_enabled: boolean;
  /** Profile, gallery and Library uploads skip review (Event uploads have their own flag). */
  uploads_auto_approved: boolean;
  storage_limit_bytes: number | null;
  storage_unlimited: boolean;
  effective_storage_limit_bytes: number | null;
  is_banned: boolean;
  ban_reason: string | null;
  ban_hides_content: boolean;
  is_on_legal_hold: boolean;
  legal_hold_note: string | null;
  /** Earlier appeals kept until the legal hold is lifted, newest first. */
  held_appeals: HeldAppeal[];
  referrer_user_id: number | null;
  referrer_display_name: string | null;
  restrictions: AdminRestriction[];
}

export interface AdminIdentity {
  sign_in_mode: 'provider' | 'embedded';
  configured_provider: string;
  binding: 'local' | 'configured_provider' | 'other_provider' | 'incomplete';
  provider: string | null;
  subject: string | null;
  provider_account_url: string | null;
}

export type RestrictionCapability = 'media.upload' | 'media.view' | 'comment.create';

export interface AdminRestriction {
  id: number;
  capability: RestrictionCapability;
  label: string;
  reason: string | null;
  expires_at: string | null;
  lifted_at: string | null;
  created_at: string | null;
  active: boolean;
}

export type UserFilter = 'all' | 'pending' | 'appeals' | 'restricted' | 'banned' | 'admins' | 'deleted';

export const FILTERS: Array<{ value: UserFilter; label: string }> = [
  { value: 'all', label: t('All') },
  { value: 'pending', label: t('Needs approval') },
  { value: 'appeals', label: t('Appeals') },
  { value: 'restricted', label: t('Restricted') },
  { value: 'banned', label: t('Suspended') },
  { value: 'admins', label: t('Admins') },
  { value: 'deleted', label: t('Deleted') },
];

export interface DirectoryResponse {
  success: boolean;
  data: AdminUser[];
  settings: { default_storage_limit_bytes: number | null };
  meta: PageMeta;
  counts: Record<UserFilter, number>;
}

export const EMPTY_COUNTS: Record<UserFilter, number> = { all: 0, pending: 0, appeals: 0, restricted: 0, banned: 0, admins: 0, deleted: 0 };
