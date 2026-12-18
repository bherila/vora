import { readInitialData } from '@/initialData';
import { moduleEnabled, sitePreference } from '@/instance';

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
