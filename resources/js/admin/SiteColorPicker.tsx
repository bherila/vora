import { type FormEvent, useEffect, useState } from 'react';

import type { SiteFeaturesState, SitePreferenceRow } from '@/admin/site-features';
import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

// The color is one of the site preferences, saved and audited with the others.
const ENDPOINT = '/api/admin/features';

function siteColor(state: SiteFeaturesState | null): SitePreferenceRow | undefined {
  return state?.preferences.find((preference) => preference.key === 'accent');
}

/** Choosing a color shows it on this page at once; everyone else sees it after it is saved. */
export function SiteColorPicker() {
  const [state, setState] = useState<SiteFeaturesState | null>(null);
  const [color, setColor] = useState('');
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');

  const show = (next: SiteFeaturesState): void => {
    setState(next);
    setColor(siteColor(next)?.value ?? '');
  };

  useEffect(() => {
    fetchWrapper.get(ENDPOINT)
      .then((response: { data: SiteFeaturesState }) => show(response.data))
      .catch(() => setError(t('The site color could not be loaded.')));
  }, []);

  useEffect(() => {
    if (color !== '') document.documentElement.dataset.accent = color;
  }, [color]);

  const row = siteColor(state);
  if (state === null || row === undefined) {
    return error ? <p role="alert" className="text-sm text-destructive">{error}</p> : <p role="status" className="text-sm">{t('Loading the site color…')}</p>;
  }

  const save = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    setBusy(true);
    setNotice('');
    setError('');
    try {
      const response = await fetchWrapper.putResponse(ENDPOINT, { revision: state.revision, features: {}, preferences: { accent: color } });
      const body = (response.data ?? {}) as { message?: string; data?: SiteFeaturesState };
      if (response.ok && body.data) {
        show(body.data);
        setNotice(t('Site color saved. Everyone sees it on their next page load.'));
      } else if (response.status === 409 && body.data) {
        // Someone changed another setting: keep this choice, ready to save again.
        setState(body.data);
        setError(t('Someone else changed the site settings, so nothing was saved. Save again to use this color.'));
      } else {
        setError(body.message ?? t('The site color could not be saved.'));
      }
    } catch {
      setError(t('The site color could not be saved. Check your connection and try again.'));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form className="space-y-4" onSubmit={(event) => void save(event)}>
      <fieldset className="space-y-3" aria-describedby="site-color-help">
        <legend className="ui-heading">{row.label}</legend>
        <p id="site-color-help" className="text-sm text-muted-foreground">{row.description}</p>
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
          {row.options.map((option) => (
            <label
              key={option.value}
              className="flex min-h-12 cursor-pointer items-center gap-3 rounded-lg bg-ui-panel px-3 text-sm font-medium has-[:checked]:bg-ui-selected has-[:checked]:font-semibold has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-foreground"
            >
              <input
                type="radio"
                className="sr-only"
                name="site-color"
                value={option.value}
                checked={color === option.value}
                disabled={busy}
                onChange={() => { setColor(option.value); setNotice(''); }}
              />
              <span aria-hidden="true" className="ui-swatch" data-accent={option.value} />
              {option.label}
            </label>
          ))}
        </div>
      </fieldset>
      <Button type="submit" disabled={busy || color === row.value}>{busy ? t('Saving…') : t('Save color')}</Button>
      {notice && <p role="status" className="text-sm">{notice}</p>}
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    </form>
  );
}
