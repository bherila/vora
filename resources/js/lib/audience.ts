import { t } from '@/lib/i18n';

// Single source of truth for the content privacy "audience" vocabulary, shared
// by media and stories so the selector options cannot drift between surfaces.
// Mirrors App\Enums\Audience on the backend.

export type Audience = 'everyone' | 'followers' | 'mutuals' | 'specific';

export interface AudienceOption {
  value: Audience;
  label: string;
}

export const AUDIENCE_SELECT_OPTIONS: AudienceOption[] = [
  { value: 'everyone', label: t('Everyone') },
  { value: 'followers', label: t('Followers') },
  { value: 'mutuals', label: t('Mutuals (people you follow back)') },
];

export const AUDIENCE_WITH_SPECIFIC_OPTIONS: AudienceOption[] = [
  ...AUDIENCE_SELECT_OPTIONS,
  { value: 'specific', label: t('Only me / specific people') },
];

/** The short name of who can see something; the options above say more. */
export function audienceName(audience: Audience): string {
  switch (audience) {
    case 'everyone': return t('Everyone');
    case 'followers': return t('Followers');
    case 'mutuals': return t('Mutuals');
    case 'specific': return t('Chosen people');
  }
}
