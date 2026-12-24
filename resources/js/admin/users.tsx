import { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AccountDetail } from '@/admin/accounts/AccountDetail';
import { type AccountDialog, BanDialog, BirthDateDialog, IssueInvitesDialog, LegalHoldDialog, RestrictionDialog } from '@/admin/accounts/AccountDialogs';
import { AccountFilters } from '@/admin/accounts/AccountFilters';
import { AccountTable } from '@/admin/accounts/AccountTable';
import { type AdminUser, type DirectoryResponse, EMPTY_COUNTS, FILTERS, type UserFilter } from '@/admin/accounts/types';
import { patchUser, useAccountActions } from '@/admin/accounts/useAccountActions';
import { AdminPage } from '@/admin/AdminPage';
import { RefusedSignIns } from '@/admin/RefusedSignIns';
import { formatStorageLimit, StorageLimitDialog } from '@/admin/StorageLimitDialog';
import { readUrlFilter, writeUrlFilter } from '@/admin/url-filters';
import { ConfirmDestructive } from '@/components/confirm-destructive';
import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { sitePreference } from '@/instance';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import type { PageMeta } from '@/media/types';

/** `#user-<id>` links (e.g. from duplicate review) name the account to open. */
function userIdFromHash(hash: string): number | null {
  const match = /^#user-(\d+)$/.exec(hash);
  const id = match ? Number(match[1]) : NaN;
  return Number.isSafeInteger(id) && id > 0 ? id : null;
}

export function AdminUsersPage() {
  const libraryForAll = sitePreference('library_access') === 'everyone';
  const [users, setUsers] = useState<AdminUser[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [refusedRefresh, setRefusedRefresh] = useState(0);
  const [defaultStorageLimit, setDefaultStorageLimit] = useState<number | null>(null);
  const [storageSettingsLoaded, setStorageSettingsLoaded] = useState(false);
  const [defaultStorageOpen, setDefaultStorageOpen] = useState(false);
  // The open account dialog, and the account it is for.
  const [dialog, setDialog] = useState<{ kind: AccountDialog; user: AdminUser } | null>(null);
  // List filtering and the detail panel's selection.
  const [filter, setFilter] = useState<UserFilter>(() => readUrlFilter('status', FILTERS.map((item) => item.value), 'all'));
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [counts, setCounts] = useState(EMPTY_COUNTS);
  const [selectedUser, setSelectedUser] = useState<AdminUser | null>(null);
  const [selectionError, setSelectionError] = useState('');
  const [selectionLoading, setSelectionLoading] = useState(false);
  const criteria = useRef({ page: 1, search: '', filter });
  const requestVersion = useRef(0);
  const selectionVersion = useRef(0);
  const [selectedId, setSelectedId] = useState<number | null>(() => userIdFromHash(window.location.hash));
  const detailRef = useRef<HTMLElement | null>(null);
  const linkedScrollDone = useRef(false);

  const loadUsers = useCallback(async (): Promise<boolean> => {
    const version = ++requestVersion.current;
    const { page, search, filter } = criteria.current;
    setLoading(true);
    setError('');
    try {
      const params = new URLSearchParams({ page: String(page), status: filter });
      if (search) params.set('search', search);
      const response = await fetchWrapper.get(`/api/admin/users?${params}`) as DirectoryResponse;
      if (version !== requestVersion.current) return false;
      if (!response.success || !response.settings || !response.meta || !response.counts) throw new Error(t('Failed to load users and storage settings.'));
      setMeta(response.meta);
      setCounts(response.counts);
      if (page > response.meta.last_page) {
        setUsers([]);
        setPage(Math.max(1, response.meta.last_page));
        return true;
      }
      setUsers(response.data);
      setDefaultStorageLimit(response.settings.default_storage_limit_bytes);
      setStorageSettingsLoaded(true);
      return true;
    } catch (err) {
      if (version !== requestVersion.current) return false;
      setError(err instanceof Error ? err.message : typeof err === 'string' ? err : t('Failed to load users.'));
      return false;
    } finally {
      if (version === requestVersion.current) setLoading(false);
    }
  }, []);

  useEffect(() => {
    criteria.current = { page, search, filter };
    void loadUsers();
    return () => { requestVersion.current += 1; };
  }, [loadUsers, page, search, filter]);

  const loadSelectedUser = useCallback(async (id: number): Promise<void> => {
    const version = ++selectionVersion.current;
    setSelectionLoading(true);
    setSelectionError('');
    setSelectedUser(null);
    try {
      const response = await fetchWrapper.get(`/api/admin/users/${id}`) as { success: boolean; data: AdminUser };
      if (!response.success || !response.data) throw new Error(t('This account is no longer available.'));
      if (version === selectionVersion.current) setSelectedUser(response.data);
    } catch (failure) {
      if (version === selectionVersion.current) setSelectionError(failure instanceof Error ? failure.message : typeof failure === 'string' ? failure : t('The selected account could not be loaded.'));
    } finally {
      if (version === selectionVersion.current) setSelectionLoading(false);
    }
  }, []);

  useEffect(() => {
    selectionVersion.current += 1;
    setSelectionError('');
    setSelectionLoading(false);
    if (selectedId !== null && !users.some((user) => user.id === selectedId) && !loading) {
      void loadSelectedUser(selectedId);
    }
    return () => { selectionVersion.current += 1; };
  }, [selectedId, users, loading, loadSelectedUser]);

  // Follow in-page account links after load as well as on arrival.
  useEffect(() => {
    const onHashChange = (): void => {
      const id = userIdFromHash(window.location.hash);
      linkedScrollDone.current = false;
      if (id !== null) setSelectedId(id);
    };
    window.addEventListener('hashchange', onHashChange);
    return () => window.removeEventListener('hashchange', onHashChange);
  }, []);

  // The list renders after the fetch, too late for the browser's own anchor
  // jump, so bring a linked account's row into view once it exists.
  useEffect(() => {
    if (linkedScrollDone.current || users.length === 0) return;
    const id = userIdFromHash(window.location.hash);
    if (id === null) return;
    const row = document.getElementById(`user-${id}`);
    const target = row ?? (selectedUser?.id === id ? detailRef.current : null);
    if (target !== null) {
      target.scrollIntoView?.({ block: row ? 'center' : 'start' });
      linkedScrollDone.current = true;
    }
  }, [users, selectedUser]);

  const actions = useAccountActions({ onSelect: setSelectedId, onError: setError, reload: loadUsers });
  const busy = loading || actions.busyId !== null;
  const closeDialog = (): void => setDialog(null);
  const target = (kind: AccountDialog): AdminUser | null => (dialog?.kind === kind ? dialog.user : null);
  const storageTarget = target('storage');
  const deleteTarget = target('delete');

  const selected = selectedId === null
    ? users[0] ?? null
    : users.find((user) => user.id === selectedId) ?? (selectedUser?.id === selectedId ? selectedUser : null);

  const resetSelection = (): void => {
    setSelectedId(null);
    setSelectedUser(null);
    setSelectionError('');
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}`);
  };

  const selectUser = (id: number): void => {
    setSelectedId(id);
    // Keep the address shareable without adding a history entry per click.
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}#user-${id}`);
    // Without room beside the list, the panel stacks under it; bring it into view.
    const detail = detailRef.current;
    if (detail && getComputedStyle(detail).position !== 'sticky') {
      detail.scrollIntoView?.({ behavior: 'smooth', block: 'start' });
    }
  };

  return (
    <AdminPage
      title={t('Users')}
      actions={(
        <section aria-labelledby="default-storage-heading" className="space-y-1 text-sm sm:text-right">
          <h2 id="default-storage-heading" className="sr-only">{t('Default account storage')}</h2>
          <p className="flex flex-wrap items-center gap-x-2 sm:justify-end">
            <span>{storageSettingsLoaded ? t('Site default storage: :default_storage_limit', { default_storage_limit: formatStorageLimit(defaultStorageLimit) }) : t('Site default storage unavailable until settings are loaded.')}</span>
            <Button variant="link" size="sm" className="h-auto px-0" disabled={loading || !storageSettingsLoaded} onClick={() => setDefaultStorageOpen(true)}>{t('Change site default')}</Button>
          </p>
          <p className="max-w-md text-xs text-muted-foreground">
            {t('Applies to accounts without their own limit, including new ones.')}{' '}{libraryForAll ? t('Library access is available to all attendees.') : t('Library access is enabled separately.')}
          </p>
        </section>
      )}
    >
      {error && (
        <div role="alert" className="mb-4 rounded border border-destructive bg-destructive/10 p-3 text-sm text-destructive">
          {error}
          <Button variant="outline" size="sm" className="ml-3" disabled={loading} onClick={() => void loadUsers()}>{t('Retry')}</Button>
        </div>
      )}

      {loading && users.length === 0 ? (
        <p className="text-muted-foreground">{t('Loading users...')}</p>
      ) : (
        // The detail panel stands beside the list where the page, not the window, has room for both.
        <div className="@container">
          <AccountFilters
            filter={filter}
            counts={counts}
            loading={loading}
            query={query}
            onQuery={setQuery}
            onFilter={(value) => {
              writeUrlFilter('status', value, 'all');
              setFilter(value);
              setPage(1);
              resetSelection();
            }}
            onSearch={() => { setSearch(query.trim()); setPage(1); resetSelection(); }}
          />

          {loading && <p role="status" className="mb-3 text-sm text-muted-foreground">{t('Loading users...')}</p>}
          <div className="grid grid-cols-1 items-start gap-6 @4xl:grid-cols-[minmax(0,1fr)_26rem]">
            <AccountTable users={users} selectedId={selected?.id ?? null} libraryForAll={libraryForAll} busy={busy} onSelect={selectUser} onChange={actions.change} />

            <aside ref={detailRef} aria-label={t('User details')} className="min-w-0 rounded-xl border @4xl:sticky @4xl:top-4">
              {selectionLoading ? <p role="status" className="p-4 text-sm">{t('Loading selected account...')}</p>
                : selectionError ? <div role="alert" className="space-y-2 p-4 text-sm"><p>{selectionError}</p><Button variant="outline" size="sm" onClick={() => { if (selectedId !== null) void loadSelectedUser(selectedId); }}>{t('Retry account')}</Button></div>
                  : selected ? <AccountDetail
                    user={selected}
                    libraryForAll={libraryForAll}
                    busy={busy || selectionLoading}
                    actions={actions}
                    onOpen={(kind, user) => setDialog({ kind, user })}
                    onAccount={(account) => {
                      // Stay on this account when it leaves the Appeals list.
                      setSelectedId(account.id);
                      setSelectedUser(account);
                      // The same list when it is not in it, or it would be fetched again and its dialog lost.
                      setUsers((current) => (current.some((item) => item.id === account.id)
                        ? current.map((item) => (item.id === account.id ? account : item)) : current));
                    }}
                    onReviewed={() => void loadUsers()}
                  /> : <p className="p-4 text-sm text-muted-foreground">{t('Select a user to see details and actions.')}</p>}
            </aside>
          </div>
          {meta && meta.last_page > 1 && <nav aria-label={t('User pages')} className="mt-4 flex items-center justify-between gap-3">
            <Button variant="outline" disabled={loading || page <= 1} onClick={() => { setPage((value) => value - 1); resetSelection(); }}>{t('Previous')}</Button>
            <span className="text-sm">{t('Page :page of :pages', { page: meta.current_page, pages: meta.last_page })}</span>
            <Button variant="outline" disabled={loading || !meta.has_more} onClick={() => { setPage((value) => value + 1); resetSelection(); }}>{t('Next')}</Button>
          </nav>}
        </div>
      )}

      <RefusedSignIns refreshKey={refusedRefresh} />

      {storageTarget && <StorageLimitDialog
        key={storageTarget.id}
        userName={storageTarget.display_name ?? storageTarget.name}
        limitBytes={storageTarget.storage_limit_bytes}
        unlimitedOverride={storageTarget.storage_unlimited}
        defaultLimitBytes={defaultStorageLimit}
        onClose={closeDialog}
        onSave={async (value) => {
          setSelectedId(storageTarget.id);
          const response = await patchUser(storageTarget.id, { ...value });
          setUsers((current) => current.map((user) => user.id === storageTarget.id ? response.data : user));
          if (!await loadUsers()) throw new Error(t('The account limit was saved, but users could not be refreshed. Try again to refresh the list.'));
        }}
      />}
      {defaultStorageOpen && <StorageLimitDialog
        userName={t('Site default')}
        siteDefault
        limitBytes={defaultStorageLimit}
        unlimitedOverride={defaultStorageLimit === null}
        defaultLimitBytes={defaultStorageLimit}
        onClose={() => setDefaultStorageOpen(false)}
        onSave={async (value) => {
          const response = await fetchWrapper.put('/api/admin/storage-settings', {
            default_storage_limit_bytes: value.storage_limit_bytes,
          }) as { success: boolean; data: { default_storage_limit_bytes: number | null } };
          const updated = response.data.default_storage_limit_bytes;
          setDefaultStorageLimit(updated);
          setUsers((current) => current.map((user) => !user.storage_unlimited && user.storage_limit_bytes === null
            ? { ...user, effective_storage_limit_bytes: updated } : user));
          if (!await loadUsers()) throw new Error(t('The site default was saved, but users could not be refreshed. Try again to refresh the list.'));
        }}
      />}
      <ConfirmDestructive
        open={deleteTarget !== null}
        title={t('Permanently delete user?')}
        description={<>
          {tx('Permanently delete :value (:email), including all of their media, characters, and uploaded files? This cannot be undone. They will not be able to sign in here again until you allow it under Refused sign-ins. To temporarily remove an account instead, ask the user to deactivate it, or use Disable.', { value: <strong>{deleteTarget?.name}</strong>, email: deleteTarget?.email })}
        </>}
        confirmLabel={t('Delete')}
        confirmTestId="admin-users-delete-confirm"
        onConfirm={() => { closeDialog(); if (deleteTarget) void actions.remove(deleteTarget, () => setRefusedRefresh((value) => value + 1)); }}
        onCancel={closeDialog}
      />

      <BirthDateDialog user={target('birthDate')} busyId={actions.busyId} onClose={closeDialog} onSave={(user, birthDate) => void actions.saveBirthDate(user, birthDate, closeDialog)} />
      <BanDialog user={target('ban')} busyId={actions.busyId} onClose={closeDialog} onSave={(user, values) => void actions.ban(user, values, closeDialog)} />
      <LegalHoldDialog user={target('legalHold')} busyId={actions.busyId} onClose={closeDialog} onSave={(user, note) => void actions.placeLegalHold(user, note, closeDialog)} />
      <IssueInvitesDialog user={target('invites')} busyId={actions.busyId} onClose={closeDialog} onSave={(user, values) => void actions.issueInvites(user, values, closeDialog)} />
      <RestrictionDialog user={target('restriction')} busyId={actions.busyId} onClose={closeDialog} onSave={(user, values) => void actions.restrict(user, values, closeDialog)} />
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-users');
if (mountEl) {
  createRoot(mountEl).render(<AdminUsersPage />);
}
