import { type FormEvent, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';

import { AccountIdentitySettings } from '@/auth/account-identity-settings';
import { ageRequirementMessage, ageVerificationMessage, getAgePolicy } from '@/auth/age-policy';
import { Avatar } from '@/components/avatar';
import { LanguagePicker } from '@/components/language-picker';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button, buttonVariants } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { libraryTerms, moduleEnabled } from '@/instance';
import { type Audience } from '@/lib/audience';
import { formatLocale, t, tc } from '@/lib/i18n';
import { StorageQuotaSummary } from '@/library/StorageQuotaSummary';
import { type AccountStorageUsage, EMPTY_STORAGE_USAGE } from '@/library/types';
import type { BorderCrop } from '@/media/CroppedImage';
import { formatBytes } from '@/media/types';
import {
  GENDER_OPTIONS,
  normalizeProfileOptionValue,
  normalizeProfileSelections,
  USER_TYPE_OPTIONS,
} from '@/profile-options';
import {
  currentBrowserPushSubscription,
  isWebPushSupported,
  subscribeBrowserToWebPush,
  unsubscribeBrowserFromWebPush,
} from '@/push';


interface UserSettingsInitialPayload {
  storage_usage?: AccountStorageUsage | null;
  name?: string | null;
  display_name?: string | null;
  birth_date?: string | null;
  email?: string | null;
  gender?: string | null;
  gender_other?: string | null;
  user_type?: string | null;
  user_type_other?: string | null;
  preferred_user_types?: unknown;
  preferred_genders?: unknown;
  profile_audience?: string | null;
  audience_user_ids?: unknown;
  id_verified_at?: string | null;
  name_locked?: boolean | null;
  provider_account_url?: string | null;
  notify_new_post?: boolean | null;
  notify_post_reaction?: boolean | null;
  notify_post_comment?: boolean | null;
  notify_follow_request?: boolean | null;
  notify_follow_accepted?: boolean | null;
  notify_co_author_invite?: boolean | null;
  notify_co_author_invite_accepted?: boolean | null;
  notify_favorite?: boolean | null;
  notify_message?: boolean | null;
  web_push_public_key?: string | null;
  web_push_subscription_count?: number | null;
  can_manage_interests?: boolean | null;
  hidden_item_count?: number | null;
}

interface UserSettingsInitialData {
  storage_usage: AccountStorageUsage;
  name: string;
  display_name: string;
  birth_date: string;
  email: string;
  gender: string;
  gender_other: string;
  user_type: string;
  user_type_other: string;
  preferred_user_types: string[];
  preferred_genders: string[];
  profile_audience: Audience;
  audience_user_ids: number[];
  id_verified_at: string | null;
  name_locked: boolean;
  /** The provider's settings page, where people manage email, password and passkeys. */
  provider_account_url: string | null;
  notify_new_post: boolean;
  notify_post_reaction: boolean;
  notify_post_comment: boolean;
  notify_follow_request: boolean;
  notify_follow_accepted: boolean;
  notify_co_author_invite: boolean;
  notify_co_author_invite_accepted: boolean;
  notify_favorite: boolean;
  notify_message: boolean;
  web_push_public_key: string;
  web_push_subscription_count: number;
  can_manage_interests: boolean;
  /** Photos and videos hidden from the person's own view; null before approval. */
  hidden_item_count: number | null;
}

interface UserSettingsResponse {
  success: boolean;
  message?: string;
  data?: {
    name: string;
    display_name: string;
    email: string;
    gender: string | null;
    gender_other: string | null;
    user_type: string | null;
    user_type_other: string | null;
    preferred_user_types: string[] | null;
    preferred_genders: string[] | null;
    profile_audience: Audience;
    audience_user_ids: number[];
    notify_new_post: boolean;
    notify_post_reaction: boolean;
    notify_post_comment: boolean;
    notify_follow_request: boolean;
    notify_follow_accepted: boolean;
    notify_co_author_invite: boolean;
    notify_co_author_invite_accepted: boolean;
    notify_favorite: boolean;
    notify_message: boolean;
  };
}

interface AccountPayload {
  name: string;
}

interface NotificationPayload {
  notify_new_post: boolean;
  notify_post_reaction: boolean;
  notify_post_comment: boolean;
  notify_follow_request: boolean;
  notify_follow_accepted: boolean;
  notify_co_author_invite: boolean;
  notify_co_author_invite_accepted: boolean;
  notify_favorite: boolean;
  notify_message: boolean;
}

interface MutedIdentity {
  type: 'user' | 'character';
  id: number;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  profile_url: string;
}

interface BlockedIdentity {
  block_id: number;
  type: 'user' | 'character';
  id: number;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  blocked_at: string | null;
}

const SETTINGS_TABS = ['account', 'notifications', 'privacy', 'security', 'data'] as const;
type SettingsTab = (typeof SETTINGS_TABS)[number];

function socialSettingsEnabled(): boolean {
  return moduleEnabled('feed') || moduleEnabled('explore') || moduleEnabled('galleries') || moduleEnabled('following') || moduleEnabled('personas') || moduleEnabled('chat') || moduleEnabled('stories');
}

function notificationSettingsEnabled(): boolean {
  return socialSettingsEnabled() || moduleEnabled('favorites');
}

function tabEnabled(tab: SettingsTab): boolean {
  return tab === 'notifications' ? notificationSettingsEnabled() : tab !== 'privacy' || socialSettingsEnabled();
}

function tabFromUrl(): SettingsTab {
  const tab = new URLSearchParams(window.location.search).get('tab');
  return SETTINGS_TABS.includes(tab as SettingsTab) && tabEnabled(tab as SettingsTab) ? tab as SettingsTab : 'account';
}

function emptyInitialData(): UserSettingsInitialData {
  return {
    name: '',
    display_name: '',
    birth_date: '',
    email: '',
    gender: '',
    gender_other: '',
    user_type: '',
    user_type_other: '',
    preferred_user_types: [],
    preferred_genders: [],
    profile_audience: 'everyone',
    audience_user_ids: [],
    id_verified_at: null,
    name_locked: false,
    provider_account_url: null,
    notify_new_post: true,
    notify_post_reaction: true,
    notify_post_comment: true,
    notify_follow_request: true,
    notify_follow_accepted: true,
    notify_co_author_invite: true,
    notify_co_author_invite_accepted: true,
    notify_favorite: true,
    notify_message: true,
    web_push_public_key: '',
    web_push_subscription_count: 0,
    storage_usage: EMPTY_STORAGE_USAGE,
    can_manage_interests: false,
    hidden_item_count: null,
  };
}

function normalizeInitialData(payload: UserSettingsInitialPayload): UserSettingsInitialData {
  return {
    name: payload.name ?? '',
    display_name: payload.display_name ?? '',
    birth_date: payload.birth_date ?? '',
    email: payload.email ?? '',
    gender: normalizeProfileOptionValue(GENDER_OPTIONS, payload.gender),
    gender_other: payload.gender_other ?? '',
    user_type: normalizeProfileOptionValue(USER_TYPE_OPTIONS, payload.user_type),
    user_type_other: payload.user_type_other ?? '',
    preferred_user_types: normalizeProfileSelections(USER_TYPE_OPTIONS, payload.preferred_user_types),
    preferred_genders: normalizeProfileSelections(GENDER_OPTIONS, payload.preferred_genders),
    profile_audience: normalizeAudience(payload.profile_audience),
    audience_user_ids: normalizeNumberList(payload.audience_user_ids),
    id_verified_at: payload.id_verified_at ?? null,
    name_locked: payload.name_locked ?? false,
    provider_account_url: httpsUrl(payload.provider_account_url),
    notify_new_post: payload.notify_new_post ?? true,
    notify_post_reaction: payload.notify_post_reaction ?? true,
    notify_post_comment: payload.notify_post_comment ?? true,
    notify_follow_request: payload.notify_follow_request ?? true,
    notify_follow_accepted: payload.notify_follow_accepted ?? true,
    notify_co_author_invite: payload.notify_co_author_invite ?? true,
    notify_co_author_invite_accepted: payload.notify_co_author_invite_accepted ?? true,
    notify_favorite: payload.notify_favorite ?? true,
    notify_message: payload.notify_message ?? true,
    web_push_public_key: payload.web_push_public_key ?? '',
    web_push_subscription_count: payload.web_push_subscription_count ?? 0,
    storage_usage: payload.storage_usage ?? EMPTY_STORAGE_USAGE,
    can_manage_interests: payload.can_manage_interests ?? false,
    hidden_item_count: payload.hidden_item_count ?? null,
  };
}

function getInitialData(): UserSettingsInitialData {
  const payload = readInitialData<{ userSettings?: UserSettingsInitialPayload }>().userSettings;
  return payload ? normalizeInitialData(payload) : emptyInitialData();
}

function normalizeAudience(value: unknown): Audience {
  return value === 'followers' || value === 'mutuals' || value === 'specific' ? value : 'everyone';
}

/** Only an absolute https: address may become the provider settings link. */
function httpsUrl(value: unknown): string | null {
  if (typeof value !== 'string') return null;
  try {
    const url = new URL(value);
    return url.protocol === 'https:' ? url.href : null;
  } catch {
    return null;
  }
}

function normalizeNumberList(value: unknown): number[] {
  return Array.isArray(value)
    ? value.filter((item): item is number => typeof item === 'number')
    : [];
}

export function UserSettingsPage() {
  const initialData = getInitialData();
  const profilesEnabled = moduleEnabled('galleries');
  const socialEnabled = socialSettingsEnabled();
  const notificationsEnabled = notificationSettingsEnabled();

  const [activeTab, setActiveTab] = useState<SettingsTab>(tabFromUrl);
  const [accountName, setAccountName] = useState(initialData.name);
  const [accountBirthDate] = useState(initialData.birth_date);
  const [accountEmail, setAccountEmail] = useState(initialData.email);
  const [accountVerificationDate] = useState(initialData.id_verified_at);
  const [nameLocked] = useState(initialData.name_locked);
  const providerAccountUrl = initialData.provider_account_url;
  const [notifyNewPost, setNotifyNewPost] = useState(initialData.notify_new_post);
  const [notifyPostReaction, setNotifyPostReaction] = useState(initialData.notify_post_reaction);
  const [notifyPostComment, setNotifyPostComment] = useState(initialData.notify_post_comment);
  const [notifyFollowRequest, setNotifyFollowRequest] = useState(initialData.notify_follow_request);
  const [notifyFollowAccepted, setNotifyFollowAccepted] = useState(initialData.notify_follow_accepted);
  const [notifyCoAuthorInvite, setNotifyCoAuthorInvite] = useState(initialData.notify_co_author_invite);
  const [notifyCoAuthorInviteAccepted, setNotifyCoAuthorInviteAccepted] = useState(initialData.notify_co_author_invite_accepted);
  const [notifyFavorite, setNotifyFavorite] = useState(initialData.notify_favorite);
  const [notifyMessage, setNotifyMessage] = useState(initialData.notify_message);
  const [pushSupported, setPushSupported] = useState(false);
  const [pushPermission, setPushPermission] = useState<NotificationPermission>('default');
  const [pushSubscribed, setPushSubscribed] = useState(false);
  // True until the browser/server ownership check resolves. The enable path
  // unsubscribes any existing browser subscription first, so the button must stay
  // disabled until we know whether this device is already subscribed — otherwise a
  // premature Enable click could destroy a valid subscription mid-check.
  const [pushStatusLoading, setPushStatusLoading] = useState(true);
  const [pushSubscriptionCount, setPushSubscriptionCount] = useState(initialData.web_push_subscription_count);
  const [pushSaving, setPushSaving] = useState(false);
  const [pushMessage, setPushMessage] = useState('');
  const [pushError, setPushError] = useState('');
  const [accountSaving, setAccountSaving] = useState(false);
  const [notificationSaving, setNotificationSaving] = useState(false);
  const [accountMessage, setAccountMessage] = useState('');
  const [accountError, setAccountError] = useState('');
  const [notificationMessage, setNotificationMessage] = useState('');
  const [notificationError, setNotificationError] = useState('');
  const [dataError, setDataError] = useState('');
  const [mutedIdentities, setMutedIdentities] = useState<MutedIdentity[]>([]);
  const [mutesLoading, setMutesLoading] = useState(false);
  const [mutesError, setMutesError] = useState('');
  const [blockedIdentities, setBlockedIdentities] = useState<BlockedIdentity[]>([]);
  const [blocksLoading, setBlocksLoading] = useState(false);
  const [blocksError, setBlocksError] = useState('');

  useEffect(() => {
    if (!notificationsEnabled) { setPushStatusLoading(false); return; }
    const supported = isWebPushSupported();
    setPushSupported(supported);
    setPushPermission(supported ? Notification.permission : 'denied');

    if (!supported) {
      setPushStatusLoading(false);
      return;
    }

    let active = true;
    currentBrowserPushSubscription()
      .then(async (subscription) => {
        if (!active) return;

        const endpoint = subscription?.endpoint ?? '';
        const status = await fetchWrapper.get(`/api/push-subscriptions${endpoint ? `?endpoint=${encodeURIComponent(endpoint)}` : ''}`).catch(() => null);
        const data = (status as { data?: { subscription_count?: number; endpoint_registered?: boolean } } | null)?.data;
        const serverCount = data?.subscription_count ?? 0;

        setPushSubscribed(subscription !== null && data?.endpoint_registered === true);
        setPushSubscriptionCount(serverCount);
      })
      .catch(() => {
        if (active) {
          setPushSubscribed(false);
        }
      })
      .finally(() => {
        if (active) {
          setPushStatusLoading(false);
        }
      });

    return () => {
      active = false;
    };
  }, [notificationsEnabled]);

  useEffect(() => {
    if (activeTab !== 'privacy' || !socialEnabled) return;

    let active = true;
    setMutesLoading(true);
    setMutesError('');
    fetchWrapper.get('/api/mutes')
      .then((response) => {
        if (active) setMutedIdentities((response as { data: MutedIdentity[] }).data);
      })
      .catch((error) => {
        if (active) setMutesError(typeof error === 'string' ? error : t('Could not load muted identities.'));
      })
      .finally(() => {
        if (active) setMutesLoading(false);
      });
    setBlocksLoading(true);
    setBlocksError('');
    fetchWrapper.get('/api/blocks')
      .then((response) => {
        if (active) setBlockedIdentities((response as { data: BlockedIdentity[] }).data);
      })
      .catch((error) => {
        if (active) setBlocksError(typeof error === 'string' ? error : t('Could not load blocked identities.'));
      })
      .finally(() => {
        if (active) setBlocksLoading(false);
      });

    return () => {
      active = false;
    };
  }, [activeTab, socialEnabled]);

  useEffect(() => {
    const handlePopState = (): void => setActiveTab(tabFromUrl());
    window.addEventListener('popstate', handlePopState);

    return () => window.removeEventListener('popstate', handlePopState);
  }, []);

  const handleTabChange = (value: string): void => {
    const nextTab = SETTINGS_TABS.includes(value as SettingsTab) && tabEnabled(value as SettingsTab) ? value as SettingsTab : 'account';
    setActiveTab(nextTab);

    const url = new URL(window.location.href);
    url.searchParams.set('tab', nextTab);
    window.history.pushState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
  };

  const applyAccountResponseData = (data: UserSettingsResponse['data']) => {
    if (!data) {
      return;
    }

    setAccountName(data.name);
    setAccountEmail(data.email);
  };

  const applyNotificationResponseData = (data: UserSettingsResponse['data']) => {
    if (!data) {
      return;
    }

    setNotifyNewPost(data.notify_new_post);
    setNotifyPostReaction(data.notify_post_reaction);
    setNotifyPostComment(data.notify_post_comment);
    setNotifyFollowRequest(data.notify_follow_request);
    setNotifyFollowAccepted(data.notify_follow_accepted);
    setNotifyCoAuthorInvite(data.notify_co_author_invite);
    setNotifyCoAuthorInviteAccepted(data.notify_co_author_invite_accepted);
    setNotifyFavorite(data.notify_favorite);
    setNotifyMessage(data.notify_message);
  };

  // Settings owns only account + security + notifications now; identity fields
  // (display name, gender, type, audience, interests, picture) are edited on
  // their dedicated persona pages.
  // Those fields are nullable/sometimes on the endpoint, so omitting them here
  // leaves them untouched — the account form can never clobber a /me edit.
  const buildNotificationPayload = (): Partial<NotificationPayload> => ({
    ...(moduleEnabled('feed') ? {
      notify_new_post: notifyNewPost,
      notify_post_reaction: notifyPostReaction,
      notify_post_comment: notifyPostComment,
    } : {}),
    ...(moduleEnabled('following') ? {
      notify_follow_request: notifyFollowRequest,
      notify_follow_accepted: notifyFollowAccepted,
    } : {}),
    ...(moduleEnabled('stories') ? {
      notify_co_author_invite: notifyCoAuthorInvite,
      notify_co_author_invite_accepted: notifyCoAuthorInviteAccepted,
    } : {}),
    ...(moduleEnabled('favorites') ? { notify_favorite: notifyFavorite } : {}),
    ...(moduleEnabled('chat') ? { notify_message: notifyMessage } : {}),
  });

  const handleDeactivateAccount = async (): Promise<void> => {
    if (!window.confirm(t('Deactivate your account? Other users will no longer be able to see you. You can reactivate any time by logging back in.'))) {
      return;
    }
    try {
      await fetchWrapper.post('/api/account/deactivate', {});
      window.location.href = '/account/deactivated';
    } catch (err) {
      setDataError(typeof err === 'string' ? err : t('Failed to deactivate account.'));
    }
  };

  const handleDeleteAccount = async (): Promise<void> => {
    if (!window.confirm(t('Delete your account? This cannot be undone by you — only an administrator can restore or permanently remove it. You will be logged out.'))) {
      return;
    }
    try {
      await fetchWrapper.post('/api/account/delete', {});
      window.location.href = '/login';
    } catch (err) {
      setDataError(typeof err === 'string' ? err : t('Failed to delete account.'));
    }
  };

  const handleExportAccount = (): void => {
    window.location.href = '/api/account/export';
  };

  const unmute = async (identity: MutedIdentity): Promise<void> => {
    setMutesError('');
    try {
      await fetchWrapper.delete('/api/mutes', { type: identity.type, id: identity.id });
      setMutedIdentities((current) => current.filter(
        (item) => item.type !== identity.type || item.id !== identity.id,
      ));
    } catch (error) {
      setMutesError(typeof error === 'string' ? error : t('Could not unmute this identity.'));
    }
  };

  const unblock = async (identity: BlockedIdentity): Promise<void> => {
    setBlocksError('');
    try {
      await fetchWrapper.delete(`/api/blocks/${identity.block_id}`);
      setBlockedIdentities((current) => current.filter((item) => item.block_id !== identity.block_id));
    } catch (error) {
      setBlocksError(typeof error === 'string' ? error : t('Could not unblock this identity.'));
    }
  };

  const handleEnablePush = async (): Promise<void> => {
    setPushSaving(true);
    setPushMessage('');
    setPushError('');

    try {
      const count = await subscribeBrowserToWebPush(initialData.web_push_public_key);
      setPushSubscriptionCount(count);
      setPushPermission(Notification.permission);
      setPushSubscribed(true);
      setPushMessage(t('Browser push enabled for this device.'));
    } catch (err) {
      setPushPermission(isWebPushSupported() ? Notification.permission : 'denied');
      setPushError(err instanceof Error ? err.message : t('Could not enable browser push.'));
    } finally {
      setPushSaving(false);
    }
  };

  const handleDisablePush = async (): Promise<void> => {
    setPushSaving(true);
    setPushMessage('');
    setPushError('');

    try {
      const count = await unsubscribeBrowserFromWebPush();
      setPushSubscriptionCount(count);
      setPushSubscribed(false);
      setPushMessage(t('Browser push disabled for this device.'));
    } catch (err) {
      setPushError(typeof err === 'string' ? err : t('Could not disable browser push.'));
    } finally {
      setPushSaving(false);
    }
  };

  const handleAccountSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();

    const name = accountName.trim();
    if (!name) {
      setAccountError(t('Real name is required.'));
      return;
    }

    setAccountSaving(true);
    setAccountError('');
    setAccountMessage('');

    try {
      const payload: AccountPayload = { name };
      const response = await fetchWrapper.patch('/api/account', payload) as UserSettingsResponse;

      setAccountMessage(response.message ?? t('Account updated.'));
      applyAccountResponseData(response.data);
    } catch (err) {
      setAccountError(typeof err === 'string' ? err : t('Failed to update account.'));
    } finally {
      setAccountSaving(false);
    }
  };

  const handleNotificationSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setNotificationSaving(true);
    setNotificationError('');
    setNotificationMessage('');

    try {
      const response = await fetchWrapper.patch('/api/account', buildNotificationPayload()) as UserSettingsResponse;

      setNotificationMessage(response.message ?? t('Notification preferences updated.'));
      applyNotificationResponseData(response.data);
    } catch (err) {
      setNotificationError(typeof err === 'string' ? err : t('Failed to update notification preferences.'));
    } finally {
      setNotificationSaving(false);
    }
  };

  return (
    <div className="mx-auto max-w-3xl space-y-6 px-4 py-8">
      <h1 className="text-2xl font-bold">{t('Settings')}</h1>

      {profilesEnabled ? <Card>
        <CardContent className="flex flex-wrap items-center justify-between gap-3 py-4">
          <div>
            <p className="font-medium">{t('Your public profile')}</p>
            <p className="text-sm text-muted-foreground">{t('Display name, photo, gender/type, audience, and interests are edited on your profile.')}</p>
          </div>
          <Button variant="outline" asChild><a href="/me/edit">{t('Edit profile')}</a></Button>
        </CardContent>
      </Card> : <AccountIdentitySettings displayName={initialData.display_name} />}

      <Tabs value={activeTab} onValueChange={handleTabChange}>
        <TabsList
          aria-label={t('Settings sections')}
          className={`grid h-auto w-full grid-cols-2 gap-1 ${socialEnabled ? 'sm:grid-cols-5' : notificationsEnabled ? 'sm:grid-cols-4' : 'sm:grid-cols-3'}`}
        >
          <TabsTrigger value="account">{t('Account')}</TabsTrigger>
          {notificationsEnabled && <TabsTrigger value="notifications">{t('Notifications')}</TabsTrigger>}
          {socialEnabled && <TabsTrigger value="privacy">{t('Privacy')}</TabsTrigger>}
          <TabsTrigger value="security">{t('Security')}</TabsTrigger>
          <TabsTrigger value="data">{t('Data & account')}</TabsTrigger>
        </TabsList>

        <TabsContent value="account" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>{t('Language')}</CardTitle>
              <CardDescription>{t('Used on every device you sign in on, and in notifications. What people write is not translated.')}</CardDescription>
            </CardHeader>
            <CardContent>
              <LanguagePicker />
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>{t('Account information')}</CardTitle>
            </CardHeader>
            <CardContent>
              {accountError && (
                <Alert variant="destructive" className="mb-4">
                  <AlertDescription>{accountError}</AlertDescription>
                </Alert>
              )}
              {accountMessage && (
                <Alert className="mb-4">
                  <AlertDescription>{accountMessage}</AlertDescription>
                </Alert>
              )}
              <form className="space-y-4" onSubmit={(event) => void handleAccountSubmit(event)}>
                <div className="space-y-1">
                  <Label htmlFor="account-name">{t('Real name')}</Label>
                  <Input
                    id="account-name"
                    value={accountName}
                    disabled={nameLocked}
                    onChange={(event) => setAccountName(event.target.value)}
                    autoComplete="name"
                    required
                  />
                  <p className="text-xs text-muted-foreground">
                    {t('Used for account review. Your real name is never displayed to others.')}
                  </p>
                </div>
                <div className="space-y-1">
                  <Label>{t('Birth date')}</Label>
                  <p className="rounded-md border border-input bg-muted/40 px-3 py-2 text-sm">
                    {accountBirthDate || t('Not provided')}
                  </p>
                  <p className="text-xs text-muted-foreground">
                    {t('Your birth date is never displayed to others. Contact an administrator if this date is incorrect.')}{' '}{getAgePolicy().minimum_age !== null && ageRequirementMessage(getAgePolicy())}{' '}{ageVerificationMessage(getAgePolicy())}
                  </p>
                </div>
                <div className="space-y-1">
                  <Label>{t('Email')}</Label>
                  <p className="rounded-md border border-input bg-muted/40 px-3 py-2 text-sm break-all">
                    {accountEmail}
                  </p>
                </div>
                <p className="text-sm text-muted-foreground">
                  {nameLocked ? t('Real name is locked by an administrator.') : t('You can edit your real name.')}
                </p>
                <p className="text-sm text-muted-foreground">
                  {t('Your email is managed by your sign-in provider.')}
                </p>
                <p className="text-sm text-muted-foreground">
                  {accountVerificationDate ? t('ID verification: Verified (:account_verification_date)', { account_verification_date: new Date(accountVerificationDate).toLocaleString(formatLocale()) }) : t('ID verification: Not verified yet')}
                </p>
                <Button type="submit" disabled={accountSaving}>
                  {accountSaving ? t('Saving...') : t('Save account information')}
                </Button>
              </form>
            </CardContent>
          </Card>
        </TabsContent>

        {notificationsEnabled && <TabsContent value="notifications">
          <Card>
            <CardHeader>
              <CardTitle>{t('Notification preferences')}</CardTitle>
              <CardDescription>
                {t('Save in-app preferences with the button below. Browser push changes save immediately for this device.')}
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-5">
              {notificationError && (
                <Alert variant="destructive">
                  <AlertDescription>{notificationError}</AlertDescription>
                </Alert>
              )}
              {notificationMessage && (
                <Alert>
                  <AlertDescription>{notificationMessage}</AlertDescription>
                </Alert>
              )}
              <form className="space-y-4" onSubmit={(event) => void handleNotificationSubmit(event)}>
                <fieldset className="space-y-3 rounded-md border border-input p-3">
                  <legend className="px-1 text-sm font-medium">{t('In-app notifications')}</legend>
                  {moduleEnabled('feed') && <><label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyNewPost} onChange={(event) => setNotifyNewPost(event.target.checked)} />
                    {t('Notify me when someone I follow posts')}
                  </label>
                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyPostReaction} onChange={(event) => setNotifyPostReaction(event.target.checked)} />
                    {t('Notify me when someone reacts to my post')}
                  </label>
                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyPostComment} onChange={(event) => setNotifyPostComment(event.target.checked)} />
                    {t('Notify me when someone comments on my post')}
                  </label></>}
                  {moduleEnabled('following') && <><label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyFollowRequest} onChange={(event) => setNotifyFollowRequest(event.target.checked)} />
                    {t('Notify me when I receive a follow request')}
                  </label>
                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyFollowAccepted} onChange={(event) => setNotifyFollowAccepted(event.target.checked)} />
                    {t('Notify me when one of my follow requests is accepted')}
                  </label></>}
                  {moduleEnabled('stories') && <><label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyCoAuthorInvite} onChange={(event) => setNotifyCoAuthorInvite(event.target.checked)} />
                    {t('Notify me when I receive a co-author invite')}
                  </label>
                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyCoAuthorInviteAccepted} onChange={(event) => setNotifyCoAuthorInviteAccepted(event.target.checked)} />
                    {t('Notify me when a co-author invite is accepted')}
                  </label></>}
                  {moduleEnabled('favorites') && <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyFavorite} onChange={(event) => setNotifyFavorite(event.target.checked)} />
                    {t('Notify me when someone favorites my content')}
                  </label>}
                  {moduleEnabled('chat') && <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={notifyMessage} onChange={(event) => setNotifyMessage(event.target.checked)} />
                    {t('Notify me when I receive a private message')}
                  </label>}
                  <p className="text-xs text-muted-foreground">
                    {t('Notifications stay in your inbox. Account verification and security emails remain separate.')}
                  </p>
                </fieldset>
                <Button type="submit" disabled={notificationSaving}>
                  {notificationSaving ? t('Saving...') : t('Save notification preferences')}
                </Button>
              </form>

              <div className="space-y-3 rounded-md border border-input p-3">
                <div>
                  <p className="text-sm font-medium">{t('Browser push notifications')}</p>
                  <p className="text-xs text-muted-foreground">{t('Enable and disable actions save immediately for this device.')}</p>
                  <p className="text-xs text-muted-foreground">
                    {pushSupported
                      ? tc('This account has :count subscribed device.|This account has :count subscribed devices.', pushSubscriptionCount)
                      : t('This browser does not support push notifications.')}
                  </p>
                </div>
                {pushMessage && <Alert><AlertDescription>{pushMessage}</AlertDescription></Alert>}
                {pushError && <Alert variant="destructive"><AlertDescription>{pushError}</AlertDescription></Alert>}
                {pushSupported && !initialData.web_push_public_key && (
                  <p className="text-sm text-muted-foreground">{t('Browser push is not configured.')}</p>
                )}
                {pushSupported && initialData.web_push_public_key && (
                  <div className="flex flex-wrap items-center gap-3">
                    <Button
                      type="button"
                      variant={pushSubscribed ? 'outline' : 'default'}
                      disabled={pushSaving || pushStatusLoading || pushPermission === 'denied'}
                      onClick={() => void (pushSubscribed ? handleDisablePush() : handleEnablePush())}
                    >
                      {pushStatusLoading ? t('Checking...') : pushSaving ? t('Saving...') : (pushSubscribed ? t('Disable on this device') : t('Enable on this device'))}
                    </Button>
                    {pushPermission === 'denied' && (
                      <span className="text-sm text-muted-foreground">{t('Push permission is blocked in this browser.')}</span>
                    )}
                  </div>
                )}
              </div>
            </CardContent>
          </Card>
        </TabsContent>}

        {socialEnabled && <TabsContent value="privacy" className="space-y-4">
          {moduleEnabled('galleries') && (
            <Card>
              <CardHeader>
                <CardTitle>{t('Privacy check')}</CardTitle>
                <CardDescription>
                  {t('Review who can see each photo and video you’ve posted, which ones Explore lists, and which have a public link.')}
                </CardDescription>
              </CardHeader>
              <CardContent>
                <Button asChild variant="outline"><a href="/me/privacy">{t('Run a privacy check')}</a></Button>
              </CardContent>
            </Card>
          )}
          {initialData.hidden_item_count !== null && (
            <Card>
              <CardHeader>
                <CardTitle>{t('Hidden items')}</CardTitle>
                <CardDescription>
                  {initialData.hidden_item_count === 0
                    ? t('You haven’t hidden any photos or videos. To stop seeing one, open it and choose Hide.')
                    : tc('You’ve hidden :count item from your own view. Everyone else still sees them.|You’ve hidden :count items from your own view. Everyone else still sees them.', initialData.hidden_item_count)}
                </CardDescription>
              </CardHeader>
              <CardContent>
                <Button asChild variant="outline"><a href="/me/hidden">{t('Review hidden items')}</a></Button>
              </CardContent>
            </Card>
          )}
          <Card>
            <CardHeader>
              <CardTitle>{t('Blocked accounts and personas')}</CardTitle>
              <CardDescription>
                {t('You can review the accounts and personas you blocked. Unblocking restores visibility, but follow relationships removed by blocking are not restored.')}
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
              {blocksError && <Alert variant="destructive"><AlertDescription>{blocksError}</AlertDescription></Alert>}
              {blocksLoading ? (
                <p className="text-sm text-muted-foreground">{t('Loading blocked identities…')}</p>
              ) : blockedIdentities.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t('You have not blocked anyone.')}</p>
              ) : (
                <ul className="divide-y rounded-md border">
                  {blockedIdentities.map((identity) => (
                    <li key={identity.block_id} className="flex items-center justify-between gap-3 p-3">
                      <div className="flex min-w-0 items-center gap-3">
                        <Avatar name={identity.display_name} src={identity.avatar_url} crop={identity.avatar_crop} sizeClassName="h-10 w-10" />
                        <div className="min-w-0">
                          <p className="truncate">
                            {identity.display_name}
                            {identity.type === 'character' && <span className="ml-2 text-xs text-muted-foreground">{t('Persona')}</span>}
                          </p>
                          {identity.blocked_at && (
                            <p className="text-xs text-muted-foreground">
                              {t('Blocked :blocked_at', { blocked_at: new Date(identity.blocked_at).toLocaleDateString(formatLocale()) })}
                            </p>
                          )}
                        </div>
                      </div>
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        aria-label={t('Unblock :name', { name: identity.display_name })}
                        onClick={() => void unblock(identity)}
                      >
                        {t('Unblock')}
                      </Button>
                    </li>
                  ))}
                </ul>
              )}
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>{t('Muted accounts and personas')}</CardTitle>
              <CardDescription>
                {t('Muted identities stay able to view and interact with you. You stop seeing that exact identity in feeds and listings, and they are not notified.')}
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
              {mutesError && <Alert variant="destructive"><AlertDescription>{mutesError}</AlertDescription></Alert>}
              {mutesLoading ? (
                <p className="text-sm text-muted-foreground">{t('Loading muted identities…')}</p>
              ) : mutedIdentities.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t('You have not muted anyone.')}</p>
              ) : (
                <ul className="divide-y rounded-md border">
                  {mutedIdentities.map((identity) => (
                    <li key={`${identity.type}:${identity.id}`} className="flex items-center justify-between gap-3 p-3">
                      <a className="flex min-w-0 items-center gap-3 underline-offset-4 hover:underline" href={identity.profile_url}>
                        <Avatar name={identity.display_name} src={identity.avatar_url} crop={identity.avatar_crop} sizeClassName="h-10 w-10" />
                        <span className="truncate">{identity.display_name}</span>
                        {identity.type === 'character' && <span className="text-xs text-muted-foreground">{t('Persona')}</span>}
                      </a>
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        aria-label={t('Unmute :name', { name: identity.display_name })}
                        onClick={() => void unmute(identity)}
                      >
                        {t('Unmute')}
                      </Button>
                    </li>
                  ))}
                </ul>
              )}
            </CardContent>
          </Card>
        </TabsContent>}

        <TabsContent value="security" className="space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>{t('Sign-in and security')}</CardTitle>
              <CardDescription>{t('Your password, passkeys and email address are managed by your sign-in provider.')}</CardDescription>
            </CardHeader>
            <CardContent>
              {providerAccountUrl !== null ? (
                <a href={providerAccountUrl} rel="noopener noreferrer" className={buttonVariants({ variant: 'outline' })}>{t('Manage sign-in settings')}</a>
              ) : (
                <p className="text-sm text-muted-foreground">{t('Sign-in settings are unavailable. Try again later or contact your administrator.')}</p>
              )}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value="data" className="space-y-4">
          {dataError && <Alert variant="destructive"><AlertDescription>{dataError}</AlertDescription></Alert>}
          <Card>
            <CardHeader>
              <CardTitle>{t('Storage usage')}</CardTitle>
              <CardDescription>
                {moduleEnabled('personas') ? t('Original photos and videos you uploaded or saved, including persona media and profile pictures. Thumbnails and processed copies are excluded. Reload this page to update usage.') : t('Original photos and videos you uploaded or saved, including profile pictures. Thumbnails and processed copies are excluded. Reload this page to update usage.')}
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
              <StorageQuotaSummary usage={initialData.storage_usage} />
              <dl className="grid gap-3 sm:grid-cols-3">
                <div>
                  <dt className="text-sm text-muted-foreground">{tc('Active files (:count)', initialData.storage_usage.active_file_count)}</dt>
                  <dd className="font-medium">{formatBytes(initialData.storage_usage.active_bytes)}</dd>
                  <dd className="text-xs text-muted-foreground">{t('Uploaded: :uploaded_bytes · Saved: :saved_bytes', { uploaded_bytes: formatBytes(initialData.storage_usage.uploaded_bytes), saved_bytes: formatBytes(initialData.storage_usage.saved_bytes) })}</dd>
                </div>
                <div>
                  <dt className="text-sm text-muted-foreground">{tc('Retained deleted files (:count)', initialData.storage_usage.retained_file_count)}</dt>
                  <dd className="font-medium">{formatBytes(initialData.storage_usage.retained_bytes)}</dd>
                </div>
                <div>
                  <dt className="text-sm text-muted-foreground">{t('Total stored originals')}</dt>
                  <dd className="font-medium">{formatBytes(initialData.storage_usage.total_bytes)}</dd>
                </div>
              </dl>
              <p className="text-sm text-muted-foreground">{t('Deleted files remain stored until permanently removed by an administrator.')}</p>
              {initialData.storage_usage.unknown_size_file_count > 0 && (
                <p className="text-sm text-muted-foreground">
                  {tc('Size unavailable for :count file; those bytes are excluded from these totals.|Size unavailable for :count files; those bytes are excluded from these totals.', initialData.storage_usage.unknown_size_file_count)}
                </p>
              )}
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>{t('Export account data')}</CardTitle>
              <CardDescription>{t('Download your account and content data, including your notes in :yours and how you organize its collections. Original files can be downloaded separately from :yours.', { yours: libraryTerms().yours })}</CardDescription>
            </CardHeader>
            <CardContent>
              <Button type="button" variant="outline" onClick={handleExportAccount}>
                {t('Export account data')}
              </Button>
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>{t('Deactivate or delete')}</CardTitle>
              <CardDescription>
                {t('Deactivating hides your account from other users and can be reversed by logging back in. Deleting is permanent for you — only an admin can restore it.')}
              </CardDescription>
            </CardHeader>
            <CardContent className="flex flex-wrap gap-3">
              <Button type="button" variant="outline" onClick={() => void handleDeactivateAccount()}>
                {t('Deactivate account')}
              </Button>
              <Button type="button" variant="destructive" onClick={() => void handleDeleteAccount()}>
                {t('Delete account')}
              </Button>
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
      <Toaster position="top-right" richColors closeButton />
    </div>
  );
}

const mountEl = document.getElementById('user-settings');
if (mountEl) {
  createRoot(mountEl).render(<UserSettingsPage />);
}
