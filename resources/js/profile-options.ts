import { t } from '@/lib/i18n';

export interface ProfileOption {
  value: string;
  label: string;
}

export const USER_TYPE_OPTIONS: readonly ProfileOption[] = [
  { value: 'human', label: t('Human') },
  { value: 'furry', label: t('Furry') },
  { value: 'other', label: t('Other') },
];

export const GENDER_OPTIONS: readonly ProfileOption[] = [
  { value: 'male', label: t('Male') },
  { value: 'female', label: t('Female') },
  { value: 'other', label: t('Other') },
];

/** What a badge shows for a saved value; "other" comes with the person's own words instead. */
export function profileOptionLabel(options: readonly ProfileOption[], value: string): string {
  return options.find((option) => option.value === value)?.label ?? value;
}

export function hasProfileOptionValue(options: readonly ProfileOption[], value: string): boolean {
  return options.some((option) => option.value === value);
}

export function normalizeProfileOptionValue(options: readonly ProfileOption[], value: unknown): string {
  return typeof value === 'string' && hasProfileOptionValue(options, value) ? value : '';
}

export function normalizeProfileSelections(options: readonly ProfileOption[], values: unknown): string[] {
  if (!Array.isArray(values)) {
    return [];
  }

  const allowedValues = new Set(options.map((option) => option.value));
  const normalized = values.filter((value): value is string => typeof value === 'string' && allowedValues.has(value));

  return normalized;
}
