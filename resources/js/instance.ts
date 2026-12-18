import { readInitialData } from '@/initialData';

/** App\Enums\SiteFeature values. */
export type InstanceModule = 'events' | 'galleries' | 'personas' | 'stories' | 'chat' | 'discussions' | 'feed' | 'explore' | 'following' | 'interests' | 'library' | 'favorites';

/** App\Enums\SitePreference values, resolved on the server. */
export interface SitePreferences {
  guest_home: 'home_page' | 'event_welcome';
  signed_in_home: 'events' | 'feed' | 'settings';
  library_access: 'per_account' | 'everyone';
  library_name: 'library' | 'my_collection';
  gallery_sort: 'taken' | 'recent';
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
