import { useCallback, useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { formatLocale, t } from '@/lib/i18n';
import type { PageMeta } from '@/media/types';

export interface RefusedSignIn {
  id: number;
  provider: string;
  subject: string;
  purged_user_id: number | null;
  refused_by: string | null;
  refused_at: string | null;
}

interface RefusedSignInsResponse {
  success: boolean;
  data: RefusedSignIn[];
  meta: PageMeta;
}

interface RefusedSignInsProps {
  /** Changes after a purge, so a new refusal shows without a reload. */
  refreshKey: number;
}

function refusedOn(value: string | null): string {
  return value ? new Date(value).toLocaleDateString(formatLocale()) : t('Unknown date');
}

function refusalText({ purged_user_id: account, refused_at, refused_by }: RefusedSignIn): string {
  const date = refusedOn(refused_at);
  const deleted = refused_by ? t('Deleted :date by :name', { date, name: refused_by }) : t('Deleted :date', { date });
  return account === null ? deleted : `${t('Former account #:id', { id: account })} · ${deleted}`;
}

/**
 * Identities refused sign-in because an administrator purged their account.
 * Allowing one again lets the next sign-in create a new, empty account.
 */
export function RefusedSignIns({ refreshKey }: RefusedSignInsProps) {
  const [refusals, setRefusals] = useState<RefusedSignIn[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const response = await fetchWrapper.get(`/api/admin/refused-sign-ins?page=${page}`) as RefusedSignInsResponse;
      setRefusals(response.data);
      setMeta(response.meta);
    } catch (err) {
      setError(typeof err === 'string' ? err : t('Refused sign-ins could not be loaded.'));
    } finally {
      setLoading(false);
    }
  }, [page]);

  useEffect(() => { void load(); }, [load, refreshKey]);

  const allow = async (refusal: RefusedSignIn) => {
    setBusyId(refusal.id);
    setError(null);
    setNotice(null);
    try {
      const response = await fetchWrapper.delete(`/api/admin/refused-sign-ins/${refusal.id}`, {}) as { message?: string };
      setNotice(response.message ?? t('This person can sign in again.'));
      await load();
    } catch (err) {
      setError(typeof err === 'string' ? err : t('The refusal could not be lifted.'));
    } finally {
      setBusyId(null);
    }
  };

  // Most sites have none: show nothing, not even a loading line, until one exists.
  if (!error && refusals.length === 0 && page === 1) {
    return notice ? <p role="status" className="mt-8 text-sm text-muted-foreground">{notice}</p> : null;
  }

  return (
    <section aria-labelledby="refused-sign-ins-heading" className="mt-8 space-y-3" data-test="admin-refused-sign-ins">
      <div className="space-y-1">
        <h2 id="refused-sign-ins-heading" className="text-lg font-semibold text-ui-title">{t('Refused sign-ins')}</h2>
        <p className="text-sm text-muted-foreground">
          {t('These sign-in identities belonged to accounts you permanently deleted. They cannot sign in here until you allow them again. Allowing one gives that person a new, empty account the next time they sign in.')}
        </p>
      </div>
      {notice && <p role="status" className="text-sm">{notice}</p>}
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      {refusals.length > 0 && (
        <ul className="divide-y rounded-xl border">
          {refusals.map((refusal) => (
            <li key={refusal.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
              <div className="min-w-0 space-y-0.5">
                <p className="break-all font-mono text-xs">{refusal.provider} · {refusal.subject}</p>
                <p className="text-muted-foreground">
                  {refusalText(refusal)}
                </p>
              </div>
              <Button size="sm" variant="outline" disabled={busyId !== null} onClick={() => { void allow(refusal); }} data-test="admin-refused-sign-ins-allow">
                {busyId === refusal.id ? t('Allowing...') : t('Allow again')}
              </Button>
            </li>
          ))}
        </ul>
      )}
      {meta && meta.last_page > 1 && <nav aria-label={t('Refused sign-in pages')} className="flex items-center justify-between gap-3">
        <Button variant="outline" size="sm" disabled={loading || page <= 1} onClick={() => setPage((value) => value - 1)}>{t('Previous')}</Button>
        <span className="text-sm">{t('Page :page of :pages', { page: meta.current_page, pages: meta.last_page })}</span>
        <Button variant="outline" size="sm" disabled={loading || !meta.has_more} onClick={() => setPage((value) => value + 1)}>{t('Next')}</Button>
      </nav>}
    </section>
  );
}
