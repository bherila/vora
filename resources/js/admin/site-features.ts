import { formatList, t } from '@/lib/i18n';

/**
 * Admin → Features: the state GET /api/admin/features returns and the pure
 * rules the page applies to a proposed configuration. Every feature, label,
 * dependency and option comes from the server (App\Enums\SiteFeature and
 * App\Enums\SitePreference), so nothing here names a particular feature.
 */

export interface SiteFeatureRow {
  key: string;
  label: string;
  description: string;
  /** Pages and menu entries that appear or disappear with the feature. */
  pages: string[];
  enabled: boolean;
  /** Keys of the features this one needs. */
  requires: string[];
}

export interface PreferenceOption {
  value: string;
  label: string;
  /** The feature this option needs to take effect, if any. */
  requires: string | null;
  /** What choosing it grants or exposes, said in the summary when it starts to apply. */
  notice: string | null;
}

export interface SitePreferenceRow {
  key: string;
  label: string;
  description: string;
  /** The feature this preference applies to; hidden while it is off. */
  feature: string | null;
  value: string;
  /** In fallback order. */
  options: PreferenceOption[];
}

export interface AuditedChange {
  kind: 'feature' | 'preference';
  key: string;
  label: string;
  from: string | null;
  to: string;
}

export interface AuditEntry {
  id: number;
  at: string;
  actor: { id: number; name: string } | null;
  source: string;
  changes: AuditedChange[];
}

export interface SiteFeaturesState {
  revision: number;
  saved: boolean;
  features: SiteFeatureRow[];
  preferences: SitePreferenceRow[];
  changes: AuditEntry[];
}

export type FeatureValues = Record<string, boolean>;
export type PreferenceValues = Record<string, string>;

export interface UnmetRequirement {
  feature: SiteFeatureRow;
  missing: SiteFeatureRow[];
}

export function featureValues(state: SiteFeaturesState): FeatureValues {
  return Object.fromEntries(state.features.map((feature) => [feature.key, feature.enabled]));
}

export function preferenceValues(state: SiteFeaturesState): PreferenceValues {
  return Object.fromEntries(state.preferences.map((preference) => [preference.key, preference.value]));
}

export function requirements(feature: SiteFeatureRow, values: FeatureValues): string[] {
  return feature.key === 'chat' && values.events ? [] : feature.requires;
}

/** Features that would be on without something they need. */
export function unmetRequirements(features: SiteFeatureRow[], values: FeatureValues): UnmetRequirement[] {
  const byKey = new Map(features.map((feature) => [feature.key, feature]));
  return features.flatMap((feature) => {
    if (!values[feature.key]) return [];
    const missing = requirements(feature, values)
      .filter((key) => !values[key])
      .map((key) => byKey.get(key))
      .filter((row): row is SiteFeatureRow => row !== undefined);
    return missing.length > 0 ? [{ feature, missing }] : [];
  });
}

/** Features that need the given one. */
export function neededBy(features: SiteFeatureRow[], key: string, values: FeatureValues): SiteFeatureRow[] {
  return features.filter((feature) => requirements(feature, values).includes(key));
}

function optionAvailable(option: PreferenceOption | undefined, values: FeatureValues): boolean {
  return option !== undefined && (option.requires === null || values[option.requires] === true);
}

/** What a preference does under these features: its value, or the first option that can take effect. */
export function effectiveOption(preference: SitePreferenceRow, value: string, values: FeatureValues): PreferenceOption | undefined {
  const chosen = preference.options.find((option) => option.value === value);
  if (optionAvailable(chosen, values)) return chosen;
  return preference.options.find((option) => optionAvailable(option, values)) ?? chosen;
}

export function preferenceApplies(preference: SitePreferenceRow, values: FeatureValues): boolean {
  return preference.feature === null || values[preference.feature] === true;
}

/**
 * What saving would do, in plain sentences, for the summary shown before
 * saving. Empty when nothing changes.
 */
export function consequences(state: SiteFeaturesState, features: FeatureValues, preferences: PreferenceValues): string[] {
  const before = featureValues(state);
  const beforePreferences = preferenceValues(state);
  const lines: string[] = [];
  const turnedOff = state.features.filter((feature) => before[feature.key] && !features[feature.key]);
  const turnedOn = state.features.filter((feature) => !before[feature.key] && features[feature.key]);

  for (const feature of turnedOff) {
    lines.push(feature.pages.length > 0 ? t(':label turns off. Removed from the site: :pages.', { label: feature.label, pages: formatList(feature.pages) }) : t(':label turns off.', { label: feature.label }));
  }
  for (const feature of turnedOn) {
    lines.push(feature.pages.length > 0 ? t(':label turns on. Added to the site: :pages.', { label: feature.label, pages: formatList(feature.pages) }) : t(':label turns on.', { label: feature.label }));
  }

  for (const preference of state.preferences) {
    const label = (value: string | undefined) => preference.options.find((option) => option.value === value)?.label ?? value ?? '';
    const saved = beforePreferences[preference.key] ?? preference.value;
    const chosen = preferences[preference.key] ?? saved;
    if (chosen !== saved && preferenceApplies(preference, features)) {
      lines.push(`${preference.label}: ${label(saved)} → ${label(chosen)}.`);
    }
    const was = effectiveOption(preference, saved, before);
    const will = effectiveOption(preference, chosen, features);
    const chosenOption = preference.options.find((option) => option.value === chosen);
    if (will !== undefined && chosenOption !== undefined && will.value !== chosenOption.value && will.value !== was?.value) {
      const needs = state.features.find((feature) => feature.key === chosenOption.requires)?.label ?? chosenOption.requires;
      lines.push(t(':label: :label2 needs :needs, so people get :label3 until it is back on.', { label: preference.label, label2: chosenOption.label, needs, label3: will.label }));
    }
  }

  for (const preference of state.preferences) {
    const notice = preference.options.find((option) => option.value === preferences[preference.key])?.notice;
    const appliedBefore = preferenceApplies(preference, before) && beforePreferences[preference.key] === preferences[preference.key];
    if (notice && preferenceApplies(preference, features) && !appliedBefore) lines.push(notice);
  }

  if (lines.length === 0) return [];
  if (turnedOff.length > 0) lines.push(t('Nothing is deleted. Turned-off content is hidden and comes back, with its current permissions, when the feature is turned on again.'));
  if (turnedOn.length > 0) lines.push(t('Nothing is published or made discoverable: existing items keep their current audience.'));
  lines.push(t('Changes apply on everyone’s next page load.'));
  return lines;
}
