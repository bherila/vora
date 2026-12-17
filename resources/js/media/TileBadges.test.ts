import { tileDuration } from '@/media/TileBadges';

describe('tileDuration', () => {
  it.each([
    [400, '0:01'],
    [8_000, '0:08'],
    [75_400, '1:15'],
    [75_600, '1:16'],
    [3_750_000, '1:02:30'],
  ])('labels %i ms as %s', (ms, label) => {
    expect(tileDuration(ms)).toBe(label);
  });
});
