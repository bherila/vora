import { useCallback, useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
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
  return value ? new Date(value).toLocaleDateString() : 'Unknown date';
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
      setError(typeof err === 'string' ? err : 'Refused sign-ins could not be loaded.');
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
      setNotice(response.message ?? 'This person can sign in again.');
      await load();
    } catch (err) {
      setError(typeof err === 'string' ? err : 'The refusal could not be lifted.');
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
        <h2 id="refused-sign-ins-heading" className="text-lg font-semibold text-ui-title">Refused sign-ins</h2>
        <p className="text-sm text-muted-foreground">
          These sign-in identities belonged to accounts you permanently deleted. They cannot sign in here until you allow
          them again. Allowing one gives that person a new, empty account the next time they sign in.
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
                  {refusal.purged_user_id !== null ? `Former account #${refusal.purged_user_id}, ` : ''}
                  deleted {refusedOn(refusal.refused_at)}{refusal.refused_by ? ` by ${refusal.refused_by}` : ''}
                </p>
              </div>
              <Button size="sm" variant="outline" disabled={busyId !== null} onClick={() => { void allow(refusal); }} data-test="admin-refused-sign-ins-allow">
                {busyId === refusal.id ? 'Allowing...' : 'Allow again'}
              </Button>
            </li>
          ))}
        </ul>
      )}
      {meta && meta.last_page > 1 && <nav aria-label="Refused sign-in pages" className="flex items-center justify-between gap-3">
        <Button variant="outline" size="sm" disabled={loading || page <= 1} onClick={() => setPage((value) => value - 1)}>Previous</Button>
        <span className="text-sm">Page {meta.current_page} of {meta.last_page}</span>
        <Button variant="outline" size="sm" disabled={loading || !meta.has_more} onClick={() => setPage((value) => value + 1)}>Next</Button>
      </nav>}
    </section>
  );
}
