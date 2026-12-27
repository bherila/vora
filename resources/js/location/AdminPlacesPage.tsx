import { type FormEvent, useEffect, useState } from 'react';

import { AdminPage } from '@/admin/AdminPage';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { formatLocale, formatNumber, t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

type ImportMode = 'update' | 'replace';
type ImportSource = 'download' | 'upload';

interface ImportResult {
  dry_run: boolean;
  parsed: number;
  added: number;
  updated: number;
  removed: number;
  kept_in_use: number;
  rehomed: number;
  accounts_affected: number;
  regions_removed: number;
  countries_removed: number;
  prune_skipped: boolean;
}

interface ImportStatus {
  state: 'running' | 'succeeded' | 'failed' | 'interrupted';
  source?: string;
  dataset?: string;
  mode?: ImportMode;
  rehome?: boolean;
  dry_run?: boolean;
  request_id?: string | null;
  started_at?: string;
  finished_at?: string;
  error?: string;
  result?: ImportResult;
}

export interface AdminPlacesData {
  dataset: string;
  datasets: string[];
  auto_refresh: boolean;
  counts: { places: number; current_places: number; regions: number; countries: number; accounts_with_location: number };
  imported_at: string | null;
  pending: { id: string; mode: ImportMode; rehome: boolean; dry_run: boolean; uploaded: boolean; source: string | null; requested_at: string | null } | null;
  status: ImportStatus | null;
  max_upload_bytes: number;
}

interface PayloadResponse { message?: string; data: AdminPlacesData }

const POLL_MS = 5000;

const DATASET_LABELS: Record<string, string> = {
  cities500: t('cities500 — places with 500+ people (largest)'),
  cities1000: t('cities1000 — 1,000+ people'),
  cities5000: t('cities5000 — 5,000+ people (recommended)'),
  cities15000: t('cities15000 — 15,000+ people (smallest)'),
};

function failureMessage(failure: unknown, fallback: string): string {
  if (typeof failure === 'string' && failure) return failure;
  return failure instanceof Error && failure.message ? failure.message : fallback;
}

function formatDate(value: string | null | undefined): string {
  return value ? new Date(value).toLocaleString(formatLocale()) : '—';
}

function formatMegabytes(bytes: number): string {
  return t(':size MB', { size: formatNumber(Math.floor(bytes / (1024 * 1024))) });
}

function ResultSummary({ status }: { status: ImportStatus }) {
  const result = status.result;
  if (!result) return null;
  const rows: Array<[string, number]> = [
    [t('Cities read'), result.parsed],
    [t('Added'), result.added],
    [t('Updated'), result.updated],
    [t('Removed'), result.removed],
    [t('Kept because someone uses them'), result.kept_in_use],
    [t('Accounts on dropped cities'), result.accounts_affected],
    [t('Accounts moved to the nearest city'), result.rehomed],
    [t('Unused regions removed'), result.regions_removed],
    [t('Unused countries removed'), result.countries_removed],
  ];
  return (
    <div className="space-y-2">
      <dl className="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-sm">
        {rows.map(([label, value]) => (
          <div key={label} className="contents">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right tabular-nums">{formatNumber(value)}</dd>
          </div>
        ))}
      </dl>
      {result.prune_skipped && (
        <p className="text-sm text-muted-foreground">{t('Nothing was removed: the file had fewer cities than the safety minimum, or pruning was off.')}</p>
      )}
    </div>
  );
}

/** Admin → City list: the GeoNames dataset, imports and their outcome. */
export function AdminPlacesPage() {
  const [data, setData] = useState<AdminPlacesData | null>(() => readInitialData<{ adminPlaces?: AdminPlacesData }>().adminPlaces ?? null);
  const [dataset, setDataset] = useState(data?.dataset ?? 'cities5000');
  const [autoRefresh, setAutoRefresh] = useState(data?.auto_refresh ?? false);
  const [mode, setMode] = useState<ImportMode>('update');
  const [rehome, setRehome] = useState(false);
  const [source, setSource] = useState<ImportSource>('download');
  const [cities, setCities] = useState<File | null>(null);
  const [admin1, setAdmin1] = useState<File | null>(null);
  const [countries, setCountries] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');

  const active = Boolean(data?.pending) || data?.status?.state === 'running';

  useEffect(() => {
    if (!active) return undefined;
    const timer = window.setInterval(() => {
      fetchWrapper.get('/api/admin/places')
        .then((response: PayloadResponse) => setData(response.data))
        .catch(() => undefined);
    }, POLL_MS);
    return () => window.clearInterval(timer);
  }, [active]);

  /**
   * Leaving Upload unmounts the file inputs, which then show nothing; drop the
   * chosen files too, so what is submitted always matches what is shown.
   */
  function chooseSource(next: ImportSource) {
    if (next !== 'upload') {
      setCities(null);
      setAdmin1(null);
      setCountries(null);
    }
    setSource(next);
  }

  async function run(action: () => Promise<PayloadResponse>, fallback: string) {
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const response = await action();
      setData(response.data);
      setNotice(response.message ?? '');
    } catch (failure) {
      setError(failureMessage(failure, fallback));
    } finally {
      setBusy(false);
    }
  }

  function saveSettings(event: FormEvent) {
    event.preventDefault();
    void run(() => fetchWrapper.put('/api/admin/places/settings', { dataset, auto_refresh: autoRefresh }), t('The settings could not be saved.'));
  }

  function queue(dryRun: boolean) {
    const body = new FormData();
    body.append('source', source);
    body.append('mode', mode);
    body.append('rehome', mode === 'replace' && rehome ? '1' : '0');
    body.append('dry_run', dryRun ? '1' : '0');
    if (source === 'upload') {
      if (cities) body.append('cities', cities);
      if (admin1) body.append('admin1', admin1);
      if (countries) body.append('countries', countries);
    }
    void run(() => fetchWrapper.post('/api/admin/places/import', body), t('The import could not be queued.'));
  }

  /** Applies the preview on screen; the server repeats its own options and files. */
  function applyPreview(previewId: string) {
    const body = new FormData();
    body.append('source', 'preview');
    body.append('preview_id', previewId);
    void run(() => fetchWrapper.post('/api/admin/places/import', body), t('The import could not be queued.'));
  }

  if (!data) return <p role="status">{t('Loading…')}</p>;

  const uploadReady = source === 'download' || (cities !== null && admin1 !== null && countries !== null);
  const status = data.status;

  return (
    <AdminPage
      width="reading"
      title={t('City list')}
      description={t('The cities people choose for their location, from a local copy of GeoNames (CC BY 4.0). Imports run in the background within a minute of being queued.')}
    >

      {error && <Alert variant="destructive"><AlertDescription>{error}</AlertDescription></Alert>}
      {notice && <Alert><AlertDescription>{notice}</AlertDescription></Alert>}

      <Card>
        <CardHeader>
          <CardTitle className="text-ui-title">{t('Current list')}</CardTitle>
          <CardDescription>{t('Last complete import: :imported_at', { imported_at: formatDate(data.imported_at) })}</CardDescription>
        </CardHeader>
        <CardContent>
          <dl className="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-sm">
            <dt className="text-muted-foreground">{t('Cities offered in search')}</dt><dd className="text-right tabular-nums">{formatNumber(data.counts.current_places)}</dd>
            <dt className="text-muted-foreground">{t('Cities stored (including ones kept for their owners)')}</dt><dd className="text-right tabular-nums">{formatNumber(data.counts.places)}</dd>
            <dt className="text-muted-foreground">{t('Regions')}</dt><dd className="text-right tabular-nums">{formatNumber(data.counts.regions)}</dd>
            <dt className="text-muted-foreground">{t('Countries')}</dt><dd className="text-right tabular-nums">{formatNumber(data.counts.countries)}</dd>
            <dt className="text-muted-foreground">{t('Accounts with a location')}</dt><dd className="text-right tabular-nums">{formatNumber(data.counts.accounts_with_location)}</dd>
          </dl>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-ui-title">{t('Settings')}</CardTitle>
          <CardDescription>{t('The dataset used by downloads and the monthly refresh.')}</CardDescription>
        </CardHeader>
        <CardContent>
          <form className="space-y-4" onSubmit={saveSettings}>
            <div className="grid gap-2">
              <Label htmlFor="places-dataset">{t('Dataset')}</Label>
              <select id="places-dataset" className="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" value={dataset} onChange={(event) => setDataset(event.target.value)} disabled={busy}>
                {data.datasets.map((value) => <option key={value} value={value}>{DATASET_LABELS[value] ?? value}</option>)}
              </select>
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={autoRefresh} onChange={(event) => setAutoRefresh(event.target.checked)} disabled={busy} />
              {t('Refresh from GeoNames every month')}
            </label>
            <Button type="submit" disabled={busy}>{t('Save settings')}</Button>
          </form>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-ui-title">{t('Import')}</CardTitle>
          <CardDescription>{t('Preview first to see what would change. Nothing removes a city someone has chosen unless you move them.')}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-5">
          <fieldset className="space-y-2">
            <legend className="text-sm font-medium">{t('Mode')}</legend>
            <label className="flex items-start gap-2 text-sm">
              <input type="radio" name="places-mode" value="update" checked={mode === 'update'} onChange={() => setMode('update')} disabled={busy} />
              <span>{tx('<strong>Update</strong> — add and refresh cities; remove cities the new data dropped unless someone uses them.', { strong: (text) => <strong>{text}</strong> })}</span>
            </label>
            <label className="flex items-start gap-2 text-sm">
              <input type="radio" name="places-mode" value="replace" checked={mode === 'replace'} onChange={() => setMode('replace')} disabled={busy} />
              <span>{tx('<strong>Replace</strong> — Update, and also remove regions and countries no city uses.', { strong: (text) => <strong>{text}</strong> })}</span>
            </label>
            {mode === 'replace' && (
              <label className="ml-6 flex items-start gap-2 text-sm">
                <input type="checkbox" checked={rehome} onChange={(event) => setRehome(event.target.checked)} disabled={busy} />
                <span>{t('Move people whose city was dropped to the nearest remaining city, then remove it. This changes the location they chose.')}</span>
              </label>
            )}
          </fieldset>

          <fieldset className="space-y-2">
            <legend className="text-sm font-medium">{t('Source')}</legend>
            <label className="flex items-center gap-2 text-sm">
              <input type="radio" name="places-source" value="download" checked={source === 'download'} onChange={() => chooseSource('download')} disabled={busy} />
              {t('Download :dataset from GeoNames', { dataset: data.dataset })}
            </label>
            <label className="flex items-center gap-2 text-sm">
              <input type="radio" name="places-source" value="upload" checked={source === 'upload'} onChange={() => chooseSource('upload')} disabled={busy} />
              {t('Upload GeoNames files')}
            </label>
            {source === 'upload' && (
              <div className="ml-6 grid gap-3">
                <p className="text-xs text-muted-foreground">
                  {t('From download.geonames.org/export/dump. Up to :max_upload_bytes each on this server.', { max_upload_bytes: formatMegabytes(data.max_upload_bytes) })}
                </p>
                <div className="grid gap-1">
                  <Label htmlFor="places-cities">{t('Cities (.zip or .txt, e.g. :dataset.zip)', { dataset: data.dataset })}</Label>
                  <input id="places-cities" type="file" accept=".zip,.txt" onChange={(event) => setCities(event.target.files?.[0] ?? null)} disabled={busy} />
                </div>
                <div className="grid gap-1">
                  <Label htmlFor="places-admin1">{t('Regions (admin1CodesASCII.txt)')}</Label>
                  <input id="places-admin1" type="file" accept=".txt" onChange={(event) => setAdmin1(event.target.files?.[0] ?? null)} disabled={busy} />
                </div>
                <div className="grid gap-1">
                  <Label htmlFor="places-countries">{t('Countries (countryInfo.txt)')}</Label>
                  <input id="places-countries" type="file" accept=".txt" onChange={(event) => setCountries(event.target.files?.[0] ?? null)} disabled={busy} />
                </div>
              </div>
            )}
          </fieldset>

          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="outline" disabled={busy || active || !uploadReady} onClick={() => queue(true)}>{t('Preview changes')}</Button>
            <Button type="button" disabled={busy || active || !uploadReady} onClick={() => queue(false)}>{t('Import now')}</Button>
          </div>
        </CardContent>
      </Card>

      {data.pending && (
        <Card>
          <CardHeader>
            <CardTitle className="text-ui-title">{t('Queued')}</CardTitle>
            <CardDescription>
              {data.pending.dry_run ? t('Preview') : t('Import')} ({[data.pending.mode, data.pending.rehome && t('moving people'), data.pending.uploaded && t('uploaded files')].filter(Boolean).join(', ')}) · {t('Requested :date. It starts within a minute.', { date: formatDate(data.pending.requested_at) })}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <Button type="button" variant="outline" disabled={busy} onClick={() => void run(() => fetchWrapper.delete('/api/admin/places/import', { id: data.pending?.id }), t('The queued import could not be cancelled.'))}>
              {t('Cancel')}
            </Button>
          </CardContent>
        </Card>
      )}

      {status && (
        <Card>
          <CardHeader>
            <CardTitle className="text-ui-title">
              {status.state === 'running' ? t('Running')
                : status.state === 'failed' ? t('Last run failed')
                  : status.state === 'interrupted' ? t('Last run was interrupted')
                    : status.dry_run ? t('Preview') : t('Last import')}
            </CardTitle>
            <CardDescription>
              {status.dry_run ? t('Preview') : t('Import')} · {status.dataset} ({[status.mode, status.rehome && t('moving people')].filter(Boolean).join(', ')}) · {t('started :date', { date: formatDate(status.started_at) })}
              {status.finished_at ? ` · ${t('finished :date', { date: formatDate(status.finished_at) })}` : ''}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-3">
            {(status.state === 'failed' || status.state === 'interrupted') && <p role="alert" className="text-sm text-destructive">{status.error}</p>}
            {status.state === 'running' && <p role="status" className="text-sm text-muted-foreground">{t('Importing… this page updates on its own.')}</p>}
            <ResultSummary status={status} />
            {status.state === 'succeeded' && status.dry_run && (status.source !== 'admin' || !status.request_id) && (
              <p className="text-sm text-muted-foreground">{t('This preview was run from the command line; apply it there with the same options.')}</p>
            )}
            {status.state === 'succeeded' && status.dry_run && status.source === 'admin' && status.request_id && (
              <Button type="button" disabled={busy || active} onClick={() => applyPreview(status.request_id as string)}>{t('Apply this preview')}</Button>
            )}
          </CardContent>
        </Card>
      )}
    </AdminPage>
  );
}
