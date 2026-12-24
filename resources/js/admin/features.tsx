import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AdminPage } from '@/admin/AdminPage';
import {
  type AuditEntry,
  consequences,
  effectiveOption,
  type FeatureValues,
  featureValues,
  neededBy,
  preferenceApplies,
  type PreferenceValues,
  preferenceValues,
  requirements,
  type SiteFeatureRow,
  type SiteFeaturesState,
  type SitePreferenceRow,
  unmetRequirements,
} from '@/admin/site-features';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { fetchWrapper } from '@/fetchWrapper';
import { formatList, formatLocale, t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

const ENDPOINT = '/api/admin/features';

interface SaveResponse {
  message?: string;
  data?: SiteFeaturesState;
  errors?: Record<string, string[]>;
}

interface FeatureSwitchProps {
  feature: SiteFeatureRow;
  features: SiteFeatureRow[];
  values: FeatureValues;
  disabled: boolean;
  onChange: (key: string, enabled: boolean) => void;
}

function FeatureSwitch({ feature, features, values, disabled, onChange }: FeatureSwitchProps) {
  const descriptionId = useId();
  const needs = requirements(feature, values)
    .map((key) => features.find((row) => row.key === key)?.label)
    .filter((label): label is string => label !== undefined);
  const dependents = neededBy(features, feature.key, values).map((row) => row.label);

  return (
    <li className="py-3">
      <label className="flex items-start gap-3">
        <Checkbox
          className="mt-0.5"
          checked={values[feature.key] === true}
          disabled={disabled}
          aria-describedby={descriptionId}
          onCheckedChange={(checked) => onChange(feature.key, checked === true)}
        />
        <span className="font-medium">{feature.label}</span>
      </label>
      <div id={descriptionId} className="ml-7 space-y-1 text-sm text-muted-foreground">
        <p>{feature.description}</p>
        {needs.length > 0 && <p>{t('Needs :needs.', { needs: needs.join(', ') })}</p>}
        {dependents.length > 0 && <p>{t('Needed by :dependents.', { dependents: dependents.join(', ') })}</p>}
      </div>
    </li>
  );
}

interface PreferenceFieldProps {
  preference: SitePreferenceRow;
  features: SiteFeatureRow[];
  values: FeatureValues;
  value: string;
  disabled: boolean;
  onChange: (key: string, value: string) => void;
}

function PreferenceField({ preference, features, values, value, disabled, onChange }: PreferenceFieldProps) {
  const descriptionId = useId();
  const effective = effectiveOption(preference, value, values);
  const chosen = preference.options.find((option) => option.value === value);
  const featureLabel = (key: string | null) => features.find((feature) => feature.key === key)?.label ?? key ?? '';

  return (
    <fieldset className="space-y-2" aria-describedby={descriptionId}>
      <legend className="font-medium">{preference.label}</legend>
      <p id={descriptionId} className="text-sm text-muted-foreground">{preference.description}</p>
      <div className="space-y-1">
        {preference.options.map((option) => {
          const unavailable = option.requires !== null && values[option.requires] !== true;
          return (
            <label key={option.value} className="flex items-center gap-2 text-sm has-[:disabled]:text-muted-foreground">
              <input
                type="radio"
                className="size-4 accent-primary"
                name={`preference-${preference.key}`}
                value={option.value}
                checked={value === option.value}
                // A saved choice stays selectable while its feature is off; a new one must work.
                disabled={disabled || (unavailable && value !== option.value)}
                onChange={() => onChange(preference.key, option.value)}
              />
              {option.label}
              {unavailable && <span className="text-xs text-muted-foreground">{t('(needs :requires)', { requires: featureLabel(option.requires) })}</span>}
            </label>
          );
        })}
      </div>
      {chosen && effective && effective.value !== chosen.value && (
        <p className="text-sm">
          {t(':label needs :requires, so people get :label2 until it is back on.', { label: chosen.label, requires: featureLabel(chosen.requires), label2: effective.label })}
        </p>
      )}
    </fieldset>
  );
}

interface RecentChangesProps {
  entries: AuditEntry[];
}

function RecentChanges({ entries }: RecentChangesProps) {
  if (entries.length === 0) return <p className="text-sm text-muted-foreground">{t('No changes have been saved here yet.')}</p>;
  const who = (entry: AuditEntry) => entry.actor?.name ?? (entry.source === 'console' ? t('An operator, from the command line') : t('A deleted account'));
  return (
    <ol className="divide-y text-sm">
      {entries.map((entry) => (
        <li key={entry.id} className="py-2">
          <p>
            <span className="font-medium">{who(entry)}</span>{' '}
            <time dateTime={entry.at} className="text-muted-foreground">{new Date(entry.at).toLocaleString(formatLocale())}</time>
          </p>
          <ul className="ml-4 list-disc">
            {entry.changes.map((change) => (
              <li key={`${change.kind}-${change.key}`}>{change.label}: {change.from ?? t('Not set')} → {change.to}</li>
            ))}
          </ul>
        </li>
      ))}
    </ol>
  );
}

export function AdminFeaturesPage() {
  const [state, setState] = useState<SiteFeaturesState | null>(null);
  const [features, setFeatures] = useState<FeatureValues>({});
  const [preferences, setPreferences] = useState<PreferenceValues>({});
  const [loadError, setLoadError] = useState('');
  const [errors, setErrors] = useState<string[]>([]);
  const [stale, setStale] = useState(false);
  const [notice, setNotice] = useState('');
  const [saving, setSaving] = useState(false);
  const problemRef = useRef<HTMLDivElement>(null);

  const reset = (next: SiteFeaturesState) => {
    setState(next);
    setFeatures(featureValues(next));
    setPreferences(preferenceValues(next));
  };

  const load = async () => {
    setLoadError('');
    try {
      const response = await fetchWrapper.get(ENDPOINT) as { data: SiteFeaturesState };
      reset(response.data);
      setStale(false);
      setErrors([]);
    } catch (error) {
      setLoadError(typeof error === 'string' ? error : t('Could not load the site features.'));
    }
  };

  useEffect(() => {
    void load();
  }, []);

  useEffect(() => {
    if (stale || errors.length > 0) problemRef.current?.focus();
  }, [stale, errors]);

  const unmet = useMemo(() => (state ? unmetRequirements(state.features, features) : []), [state, features]);
  const summary = useMemo(() => (state ? consequences(state, features, preferences) : []), [state, features, preferences]);
  const dirty = state !== null && (
    state.features.some((feature) => feature.enabled !== features[feature.key])
    || state.preferences.some((preference) => preference.value !== preferences[preference.key])
  );

  const setFeature = (key: string, enabled: boolean) => {
    setNotice('');
    setFeatures((current) => ({ ...current, [key]: enabled }));
  };
  const setPreference = (key: string, value: string) => {
    setNotice('');
    setPreferences((current) => ({ ...current, [key]: value }));
  };

  const save = async () => {
    if (state === null || unmet.length > 0) return;
    setSaving(true);
    setErrors([]);
    setNotice('');
    try {
      const response = await fetchWrapper.putResponse(ENDPOINT, { revision: state.revision, features, preferences });
      const body = (response.data ?? {}) as SaveResponse;
      if (response.ok && body.data) {
        reset(body.data);
        setNotice(body.message ?? t('Saved.'));
      } else if (response.status === 409) {
        setStale(true);
      } else if (response.status === 422 && body.errors) {
        setErrors(Object.values(body.errors).flat());
      } else if (response.status === 429) {
        setErrors([t('Too many saves in a short time. Wait a minute, then save again.')]);
      } else {
        setErrors([body.message ?? t('The settings could not be saved.')]);
      }
    } catch {
      setErrors([t('The settings could not be saved. Check your connection and try again.')]);
    } finally {
      setSaving(false);
    }
  };

  if (state === null) {
    return (
      <AdminPage title={t('Features')} width="reading">
        {loadError ? <p role="alert" className="text-sm text-destructive">{loadError}</p> : <p role="status">{t('Loading features…')}</p>}
      </AdminPage>
    );
  }

  // The site color is chosen on Admin → Appearance, where it can be previewed.
  const visiblePreferences = state.preferences.filter((preference) => preference.key !== 'accent' && preferenceApplies(preference, features));
  const locked = saving || stale;

  return (
    <AdminPage
      width="reading"
      title={t('Features')}
      description={t('Choose what this site offers. Turning a feature off hides it everywhere without deleting anything, and turning it on publishes nothing. All changes are saved together.')}
    >

      <div ref={problemRef} tabIndex={-1} className="space-y-3 outline-none">
        {stale && (
          <Alert variant="destructive">
            <AlertTitle>{t('Someone changed these settings')}</AlertTitle>
            <AlertDescription>
              <p>{t('Another admin saved changes after you opened this page, so yours were not saved. Reload to see the current settings, then make your changes again.')}</p>
              <Button type="button" variant="outline" onClick={() => void load()}>{t('Reload settings')}</Button>
            </AlertDescription>
          </Alert>
        )}
        {errors.length > 0 && (
          <Alert variant="destructive">
            <AlertTitle>{t('Nothing was saved')}</AlertTitle>
            <AlertDescription>
              <ul className="list-disc pl-4">{errors.map((message) => <li key={message}>{message}</li>)}</ul>
            </AlertDescription>
          </Alert>
        )}
      </div>

      <form className="space-y-8" onSubmit={(event) => { event.preventDefault(); void save(); }}>
        <fieldset className="space-y-2">
          <legend className="text-lg font-semibold text-ui-title">{t('Available features')}</legend>
          <ul className="divide-y">
            {state.features.map((feature) => (
              <FeatureSwitch key={feature.key} feature={feature} features={state.features} values={features} disabled={locked} onChange={setFeature} />
            ))}
          </ul>
        </fieldset>

        {unmet.length > 0 && (
          <section aria-labelledby="feature-conflicts-heading" className="space-y-3 rounded-md border border-destructive/50 p-4">
            <h2 id="feature-conflicts-heading" className="font-semibold">{t('Resolve before saving')}</h2>
            <ul className="space-y-3" aria-live="polite">
              {unmet.map(({ feature, missing }) => {
                const names = formatList(missing.map((row) => row.label));
                return (
                  <li key={feature.key} className="space-y-2 text-sm">
                    <p>{t(':label needs :names.', { label: feature.label, names })}</p>
                    <div className="flex flex-wrap gap-2">
                      <Button type="button" size="sm" variant="outline" disabled={locked} onClick={() => missing.forEach((row) => setFeature(row.key, true))}>
                        {t('Turn on :names', { names })}
                      </Button>
                      <Button type="button" size="sm" variant="outline" disabled={locked} onClick={() => setFeature(feature.key, false)}>
                        {t('Turn off :label', { label: feature.label })}
                      </Button>
                    </div>
                  </li>
                );
              })}
            </ul>
          </section>
        )}

        <section aria-labelledby="site-preferences-heading" className="space-y-6">
          <div className="space-y-1">
            <h2 id="site-preferences-heading" className="text-lg font-semibold text-ui-title">{t('Site preferences')}</h2>
            <p className="text-sm text-muted-foreground">{t('These change how the site works, not what it offers. Preferences for a feature that is off are hidden.')}</p>
          </div>
          {visiblePreferences.map((preference) => (
            <PreferenceField
              key={preference.key}
              preference={preference}
              features={state.features}
              values={features}
              value={preferences[preference.key] ?? preference.value}
              disabled={locked}
              onChange={setPreference}
            />
          ))}
        </section>

        <section aria-labelledby="save-summary-heading" className="space-y-3 rounded-md border p-4">
          <h2 id="save-summary-heading" className="font-semibold">{t('Before you save')}</h2>
          <div aria-live="polite">
            {summary.length > 0
              ? <ul className="list-disc space-y-1 pl-4 text-sm">{summary.map((line) => <li key={line}>{line}</li>)}</ul>
              : <p className="text-sm text-muted-foreground">{t('No changes yet.')}</p>}
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <Button type="submit" disabled={locked || !dirty || unmet.length > 0}>{saving ? t('Saving…') : t('Save changes')}</Button>
            <Button type="button" variant="ghost" disabled={locked || !dirty} onClick={() => { setErrors([]); reset(state); }}>{t('Discard changes')}</Button>
          </div>
          <p role="status" className="text-sm">{notice}</p>
        </section>
      </form>

      <section aria-labelledby="related-settings-heading" className="space-y-2">
        <h2 id="related-settings-heading" className="text-lg font-semibold text-ui-title">{t('Related settings')}</h2>
        <ul className="list-disc space-y-1 pl-4 text-sm">
          <li>{tx('<a>Appearance</a>: the site color, app icon and Home Screen name.', { a: (text) => <a className="underline underline-offset-4" href="/admin/app-icon">{text}</a> })}</li>
          <li>{tx('<a>Invites & signups</a>: registration and age requirements.', { a: (text) => <a className="underline underline-offset-4" href="/admin/invites">{text}</a> })}</li>
          <li>{tx('<a>Users</a>: Library access, storage limits and upload review for each account.', { a: (text) => <a className="underline underline-offset-4" href="/admin/users">{text}</a> })}</li>
          <li>{tx('<a>Media review</a>: uploads waiting for review.', { a: (text) => <a className="underline underline-offset-4" href="/admin/media">{text}</a> })}</li>
        </ul>
      </section>

      <section aria-labelledby="recent-changes-heading" className="space-y-2">
        <h2 id="recent-changes-heading" className="text-lg font-semibold text-ui-title">{t('Recent changes')}</h2>
        <RecentChanges entries={state.changes} />
      </section>
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-features');
if (mountEl) {
  createRoot(mountEl).render(<AdminFeaturesPage />);
}
