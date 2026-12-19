import { exploreItemHref, exploreUrl, MAX_EXPLORE_INTERESTS, parseExploreQuery, parseInterestIds, serializeExploreQuery } from './exploreUrlState';

describe('parseExploreQuery', () => {
  it('reads the tab, type and interests', () => {
    expect(parseExploreQuery('?tab=stories&type=video&interests=3,7')).toEqual({ tab: 'stories', type: 'video', interestIds: [3, 7] });
  });

  it('falls back to defaults, and tells a missing interests param from an empty one', () => {
    expect(parseExploreQuery('')).toEqual({ tab: 'media', type: 'all', interestIds: null });
    expect(parseExploreQuery('?interests=')).toEqual({ tab: 'media', type: 'all', interestIds: [] });
  });

  it('ignores an unknown tab or type', () => {
    expect(parseExploreQuery('?tab=admin&type=gif')).toEqual({ tab: 'media', type: 'all', interestIds: null });
    expect(parseExploreQuery('?tab=STORIES&type=all')).toMatchObject({ tab: 'media', type: 'all' });
  });

  it('ignores the legacy array form of the interests param', () => {
    expect(parseExploreQuery('?interests[]=3').interestIds).toBeNull();
  });
});

describe('parseInterestIds', () => {
  it('keeps positive integers once, in order', () => {
    expect(parseInterestIds('7, 3,x,7,0,-2,1.5,,003,1e3')).toEqual([7, 3]);
  });

  it('drops ids too long to be safe integers', () => {
    expect(parseInterestIds('1234567890123456,5')).toEqual([5]);
  });

  it('caps the selection at the listing APIs limit', () => {
    const raw = Array.from({ length: MAX_EXPLORE_INTERESTS + 20 }, (_, i) => i + 1).join(',');
    const ids = parseInterestIds(raw);
    expect(ids).toHaveLength(MAX_EXPLORE_INTERESTS);
    expect(ids[MAX_EXPLORE_INTERESTS - 1]).toBe(MAX_EXPLORE_INTERESTS);
  });
});

describe('serializeExploreQuery', () => {
  it('leaves out every default', () => {
    expect(serializeExploreQuery({ tab: 'media', type: 'all', interestIds: [2, 1] }, [1, 2])).toBe('');
  });

  it('writes non-default values with readable commas', () => {
    expect(serializeExploreQuery({ tab: 'personas', type: 'photo', interestIds: [3, 7] }, [1])).toBe('tab=personas&type=photo&interests=3,7');
  });

  it('writes an explicit empty selection only when the viewer has defaults', () => {
    expect(serializeExploreQuery({ tab: 'media', type: 'all', interestIds: [] }, [1])).toBe('interests=');
    expect(serializeExploreQuery({ tab: 'media', type: 'all', interestIds: [] }, [])).toBe('');
  });

  it('round-trips through the parser', () => {
    const state = { tab: 'stories', type: 'video', interestIds: [9, 4] } as const;
    expect(parseExploreQuery(`?${serializeExploreQuery({ ...state, interestIds: [...state.interestIds] }, [])}`)).toEqual({ ...state, interestIds: [9, 4] });
  });
});

describe('exploreUrl', () => {
  it('replaces its own params and keeps any others and the hash', () => {
    expect(exploreUrl('tab=stories', { pathname: '/explore', search: '?ref=mail&tab=personas&interests=1', hash: '#top' }))
      .toBe('/explore?ref=mail&tab=stories#top');
  });

  it('drops the question mark when nothing is left', () => {
    expect(exploreUrl('', { pathname: '/explore', search: '?type=video', hash: '' })).toBe('/explore');
  });
});

describe('exploreItemHref', () => {
  it('carries the Explore view as `from`, defaults left out', () => {
    expect(exploreItemHref('01ABC', { type: 'all', interestIds: [3] }, [3])).toBe('/m/01ABC?from=%2Fexplore');
    expect(exploreItemHref('01ABC', { type: 'video', interestIds: [3, 7] }, [3]))
      .toBe('/m/01ABC?from=%2Fexplore%3Ftype%3Dvideo%26interests%3D3%2C7');
  });

  it('keeps an explicit empty selection, which means everything', () => {
    expect(exploreItemHref('01ABC', { type: 'all', interestIds: [] }, [3])).toBe('/m/01ABC?from=%2Fexplore%3Finterests%3D');
  });
});
