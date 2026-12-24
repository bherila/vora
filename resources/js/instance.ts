import type { Accent } from 'bwh-ui';

import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';

/** App\Enums\SiteFeature values. */
export type InstanceModule = 'events' | 'galleries' | 'personas' | 'stories' | 'chat' | 'discussions' | 'feed' | 'explore' | 'following' | 'interests' | 'library' | 'favorites';

/** App\Enums\SitePreference values, resolved on the server. */
export interface SitePreferences {
  guest_home: 'home_page' | 'event_welcome';
  signed_in_home: 'events' | 'feed' | 'settings';
  library_access: 'per_account' | 'everyone';
  library_name: 'library' | 'my_collection';
  gallery_sort: 'taken' | 'recent';
  accent: Accent;
}

/** The layout's `instance` initial data, from App\Support\SiteFeatures::bootstrap(). */
export interface InstanceBootstrap {
  instance?: {
    modules?: Partial<Record<InstanceModule, boolean>>;
    preferences?: Partial<SitePreferences>;
    home_path?: string;
  };
}

/** Existing installations keep their modules when optional bootstrap is absent. */
export function moduleEnabled(name: InstanceModule): boolean {
  return readInitialData<InstanceBootstrap>().instance?.modules?.[name] ?? name !== 'events';
}

type DefaultedPreferences = Pick<SitePreferences, 'guest_home' | 'library_access' | 'library_name' | 'gallery_sort'>;

const PREFERENCE_DEFAULTS: DefaultedPreferences = {
  guest_home: 'home_page',
  library_access: 'per_account',
  library_name: 'library',
  gallery_sort: 'taken',
};

/** A resolved site preference; the usual community value when bootstrap is absent. */
export function sitePreference<K extends keyof DefaultedPreferences>(name: K): DefaultedPreferences[K] {
  return readInitialData<InstanceBootstrap>().instance?.preferences?.[name] ?? PREFERENCE_DEFAULTS[name];
}

/**
 * What this site calls each person's Library (Admin → Features), in the forms
 * pages need. "Collections" always means the optional groups inside it, which
 * the owner organizes privately; an Event is an audience, never a collection.
 * App\Support\SiteFeatures::libraryName() and yourLibrary() say the same on
 * the server.
 */
export interface LibraryTerms {
  /** In headings, menus, links and buttons: "Library" or "My collection". */
  name: string;
  /** The viewer's own, mid-sentence: "your Library" or "My collection". */
  yours: string;
  /** As an upload destination, outside any collection. */
  unfiled: string;
  /** Removing one item from it, and from all its collections. */
  removeItem: string;
  /** Removing several. */
  removeItems: string;
}

const LIBRARY_TERMS: Record<SitePreferences['library_name'], LibraryTerms> = {
  library: { name: t('Library'), yours: t('your Library'), unfiled: t('Not in a collection'), removeItem: t('Remove from Library'), removeItems: t('Remove from Library') },
  // "Remove from My collection" would sit beside "Remove from collection".
  my_collection: { name: t('My collection'), yours: t('My collection'), unfiled: t('Not in a collection'), removeItem: t('Remove item'), removeItems: t('Remove items') },
};

/** The Library's name on this site, in every form a page uses. */
export function libraryTerms(): LibraryTerms {
  return LIBRARY_TERMS[sitePreference('library_name')] ?? LIBRARY_TERMS.library;
}
