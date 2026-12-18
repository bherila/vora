import { readInitialData } from '@/initialData';
import { libraryTerms, moduleEnabled, sitePreference } from '@/instance';

jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));

describe('instance modules', () => {
  it('preserves existing modules and leaves Events opt-in without bootstrap', () => {
    jest.mocked(readInitialData).mockReturnValue({});
    expect(moduleEnabled('personas')).toBe(true);
    expect(moduleEnabled('galleries')).toBe(true);
    expect(moduleEnabled('feed')).toBe(true);
    expect(moduleEnabled('library')).toBe(true);
    expect(moduleEnabled('events')).toBe(false);
    expect(sitePreference('library_access')).toBe('per_account');
    expect(sitePreference('library_name')).toBe('library');
    expect(sitePreference('guest_home')).toBe('home_page');
  });

  it('follows the resolved features and preferences, not a deployment profile', () => {
    jest.mocked(readInitialData).mockReturnValue({ instance: {
      modules: { personas: false, galleries: false, following: false, events: true, library: false },
      preferences: { library_access: 'everyone', library_name: 'my_collection' },
    } });
    expect(moduleEnabled('events')).toBe(true);
    expect(moduleEnabled('personas')).toBe(false);
    expect(moduleEnabled('galleries')).toBe(false);
    expect(moduleEnabled('following')).toBe(false);
    expect(moduleEnabled('library')).toBe(false);
    expect(moduleEnabled('favorites')).toBe(true);
    expect(sitePreference('library_access')).toBe('everyone');
    expect(sitePreference('library_name')).toBe('my_collection');
  });

  it('keeps preferences independent of the enabled modules', () => {
    jest.mocked(readInitialData).mockReturnValue({ instance: { modules: { events: true }, preferences: { guest_home: 'event_welcome', library_access: 'per_account', library_name: 'library' } } });
    expect(sitePreference('guest_home')).toBe('event_welcome');
    expect(sitePreference('library_access')).toBe('per_account');
    expect(sitePreference('library_name')).toBe('library');
  });
});

describe('libraryTerms', () => {
  it('calls it the Library by default, in every form a page uses', () => {
    jest.mocked(readInitialData).mockReturnValue({});
    expect(libraryTerms()).toEqual({ name: 'Library', yours: 'your Library', unfiled: 'Library (no collection)', removeItem: 'Remove from Library', removeItems: 'Remove from Library' });
  });

  it('uses My collection as one name, and keeps collections for the groups inside it', () => {
    jest.mocked(readInitialData).mockReturnValue({ instance: { preferences: { library_name: 'my_collection' } } });
    const terms = libraryTerms();
    expect(terms.name).toBe('My collection');
    expect(terms.yours).toBe('My collection');
    expect(terms.unfiled).toBe('My collection (no collection)');
    // Never "Remove from My collection" beside "Remove from collection".
    expect([terms.removeItem, terms.removeItems]).toEqual(['Remove item', 'Remove items']);
    expect(Object.values(terms).some((text) => /\bmy collection\b|your collection/.test(text))).toBe(false);
  });
});
