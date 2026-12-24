import { type FormEvent, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AdminPage } from '@/admin/AdminPage';
import { SiteColorPicker } from '@/admin/SiteColorPicker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

interface AppIconData {
  app_name: string;
  short_name: string | null;
  icon_url: string | null;
  apple_touch_icon_url: string | null;
}

function failureMessage(failure: unknown, fallback: string): string {
  if (typeof failure === 'string' && failure) return failure;
  return failure instanceof Error && failure.message ? failure.message : fallback;
}

/**
 * This installation's Home Screen and browser icon. It is stored on the
 * server, so each installation can have its own without changing the code.
 */
export function AppIconPage() {
  const [data, setData] = useState<AppIconData | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [shortName, setShortName] = useState('');

  useEffect(() => {
    fetchWrapper.get('/api/admin/app-icon')
      .then((response: { data: AppIconData }) => { setData(response.data); setShortName(response.data.short_name ?? ''); })
      .catch((failure: unknown) => setError(failureMessage(failure, t('The current icon could not be loaded.'))));
  }, []);

  const upload = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    if (!file) return;
    const body = new FormData();
    body.append('icon', file);
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const response = await fetchWrapper.post('/api/admin/app-icon', body) as { data: AppIconData };
      setData(response.data);
      setFile(null);
      setNotice(t('Icon updated. Devices pick it up the next time the site is added to a Home Screen.'));
    } catch (failure) {
      setError(failureMessage(failure, t('The icon could not be uploaded.')));
    } finally {
      setBusy(false);
    }
  };

  const saveShortName = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const response = await fetchWrapper.put('/api/admin/app-icon/short-name', { short_name: shortName.trim() || null }) as { data: AppIconData };
      setData(response.data);
      setShortName(response.data.short_name ?? '');
      setNotice(response.data.short_name ? t('Home Screen name saved.') : t('Home Screen name cleared; :app_name is used.', { app_name: response.data.app_name }));
    } catch (failure) {
      setError(failureMessage(failure, t('The Home Screen name could not be saved.')));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (): Promise<void> => {
    setBusy(true);
    setError('');
    setNotice('');
    try {
      const response = await fetchWrapper.delete('/api/admin/app-icon') as { data: AppIconData };
      setData(response.data);
      setNotice(t('Icon removed.'));
    } catch (failure) {
      setError(failureMessage(failure, t('The icon could not be removed.')));
    } finally {
      setBusy(false);
    }
  };

  return <AdminPage title={t('Appearance')} description={t('How this site looks to everyone who uses it.')} width="reading">
    <SiteColorPicker />
    <section aria-labelledby="app-icon-heading" className="space-y-1">
      <h2 id="app-icon-heading" className="ui-heading">{t('App icon & name')}</h2>
      <p className="text-sm text-muted-foreground">{t('Shown in browser tabs and when someone adds :app_name to their Home Screen. Use a square PNG, JPEG or WebP image, at least 512 pixels wide.', { app_name: data?.app_name ?? t('this site') })}</p>
    </section>
    {data && <section aria-label={t('Current icon')} className="flex items-center gap-4">
      {data.apple_touch_icon_url
        ? <img src={data.apple_touch_icon_url} alt={t('Current app icon')} width={90} height={90} className="size-[90px] rounded-[20px] border" />
        : <div className="flex size-[90px] items-center justify-center rounded-[20px] border text-xs text-muted-foreground">{t('No icon')}</div>}
      <div className="space-y-2 text-sm">
        <p className="font-medium">{data.short_name ?? data.app_name}</p>
        {data.icon_url && <Button variant="outline" size="sm" disabled={busy} onClick={() => void remove()}>{t('Remove icon')}</Button>}
      </div>
    </section>}
    <form className="grid gap-3" onSubmit={(event) => void upload(event)}>
      <div className="grid gap-1">
        <Label htmlFor="app-icon-file">{data?.icon_url ? t('Replace icon') : t('Upload icon')}</Label>
        <Input id="app-icon-file" type="file" accept="image/png,image/jpeg,image/webp" onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
      </div>
      <Button type="submit" className="w-fit" disabled={busy || !file}>{busy ? t('Saving…') : t('Save icon')}</Button>
    </form>
    <form className="grid gap-3" onSubmit={(event) => void saveShortName(event)}>
      <div className="grid gap-1">
        <Label htmlFor="app-short-name">{t('Home Screen name')}</Label>
        <Input id="app-short-name" maxLength={30} placeholder={data?.app_name} value={shortName} onChange={(event) => setShortName(event.target.value)} aria-describedby="app-short-name-help" />
        <p id="app-short-name-help" className="text-xs text-muted-foreground">{t('The label under the icon. About 12 characters fit without being cut off. Leave empty to use :app_name.', { app_name: data?.app_name ?? t('the site name') })}</p>
      </div>
      <Button type="submit" variant="outline" className="w-fit" disabled={busy || !data}>{t('Save name')}</Button>
    </form>
    {notice && <p role="status" className="text-sm">{notice}</p>}
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
  </AdminPage>;
}

const mountEl = document.getElementById('admin-app-icon');
if (mountEl) createRoot(mountEl).render(<AppIconPage />);
