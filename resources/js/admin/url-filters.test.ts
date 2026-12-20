import { readUrlFilter, writeUrlFilter } from './url-filters';

const STATUSES = ['open', 'resolved', 'all'] as const;

afterEach(() => {
  window.history.replaceState(null, '', '/');
});

describe('readUrlFilter', () => {
  it('reads an allowed value from the query string', () => {
    window.history.replaceState(null, '', '/admin/reports?status=resolved');

    expect(readUrlFilter('status', STATUSES, 'open')).toBe('resolved');
  });

  it('falls back to the default for a missing or unknown value', () => {
    window.history.replaceState(null, '', '/admin/reports');
    expect(readUrlFilter('status', STATUSES, 'open')).toBe('open');

    window.history.replaceState(null, '', '/admin/reports?status=bogus');
    expect(readUrlFilter('status', STATUSES, 'open')).toBe('open');
  });
});

describe('writeUrlFilter', () => {
  it('sets the value and keeps other parameters, the hash and the history state', () => {
    window.history.replaceState({ kept: true }, '', '/admin/posts?tab=comments#top');
    const entries = window.history.length;

    writeUrlFilter('status', 'rejected', 'pending');

    expect(`${window.location.pathname}${window.location.search}${window.location.hash}`).toBe('/admin/posts?tab=comments&status=rejected#top');
    expect(window.history.state).toEqual({ kept: true });
    expect(window.history.length).toBe(entries);
  });

  it('drops the parameter when the default is chosen', () => {
    window.history.replaceState(null, '', '/admin/posts?status=rejected&tab=comments');

    writeUrlFilter('status', 'pending', 'pending');

    expect(window.location.search).toBe('?tab=comments');
  });
});
