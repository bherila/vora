import { advance, currentPhoto, EMPTY_PLAYLIST, goBack, type Playlist, type SlideshowPhoto, syncPlaylist, upcomingPhoto } from '@/events/slideshow-playlist';

const photo = (ulid: string): SlideshowPhoto => ({ ulid, url: `/${ulid}`, uploader: 'Sam' });
const list = (...ulids: string[]): SlideshowPhoto[] => ulids.map(photo);
/** Swaps nothing, so a round keeps the order it was given. */
const inOrder = (): number => 0.999;
const on = (playlist: Playlist): string | undefined => currentPhoto(playlist)?.ulid;

function play(playlist: Playlist, count: number): string[] {
  const shown: string[] = [];
  let state = playlist;
  for (let index = 0; index < count; index++) {
    state = advance(state, inOrder);
    shown.push(on(state) ?? '');
  }
  return shown;
}

describe('slideshow playlist', () => {
  test('shows every photo once before any comes back, and never one twice in a row', () => {
    const opened = syncPlaylist(EMPTY_PLAYLIST, list('a', 'b', 'c'));
    const first = [on(opened), ...play(opened, 2)];
    expect(first).toHaveLength(3);
    expect(new Set(first)).toEqual(new Set(['a', 'b', 'c']));

    let state = opened;
    for (let index = 0; index < 60; index++) {
      const before = on(state);
      state = advance(state);
      expect(on(state)).not.toBe(before);
    }
  });

  test('photos that arrive come next, oldest arrival first, then the round goes on', () => {
    const opened = syncPlaylist(EMPTY_PLAYLIST, list('a', 'b', 'c'), inOrder);
    expect(on(opened)).toBe('a');
    const later = syncPlaylist(opened, list('new2', 'new1', 'a', 'b', 'c'), inOrder);
    expect(on(later)).toBe('a');
    expect(upcomingPhoto(later)?.ulid).toBe('new1');
    expect(play(later, 4)).toEqual(['new1', 'new2', 'b', 'c']);
  });

  test('a photo taken down leaves the screen at once and is not shown again', () => {
    const opened = syncPlaylist(EMPTY_PLAYLIST, list('a', 'b', 'c'), inOrder);
    const later = syncPlaylist(opened, list('b', 'c'), inOrder);
    expect(on(later)).toBe('b');
    expect(play(later, 6)).not.toContain('a');
    expect(on(syncPlaylist(later, [], inOrder))).toBeUndefined();
  });

  test('a photo that comes back joins the round without counting as new', () => {
    const opened = syncPlaylist(EMPTY_PLAYLIST, list('a', 'b', 'c'), inOrder);
    const without = syncPlaylist(opened, list('a', 'b'), inOrder);
    const again = syncPlaylist(without, list('c', 'a', 'b'), inOrder);
    expect(again.arrivals).toEqual([]);
    expect(play(again, 2)).toEqual(['b', 'c']);
  });

  test('starts with the first arrival when it opened before any photo', () => {
    const waiting = syncPlaylist(EMPTY_PLAYLIST, []);
    expect(on(waiting)).toBeUndefined();
    const started = syncPlaylist(waiting, list('a'), inOrder);
    expect(on(started)).toBe('a');
    expect(on(advance(started))).toBe('a');
    expect(play(syncPlaylist(started, list('b', 'a'), inOrder), 3)).toEqual(['b', 'a', 'b']);
  });

  test('goes back through what was shown and forward again', () => {
    const opened = syncPlaylist(EMPTY_PLAYLIST, list('a', 'b', 'c'), inOrder);
    const third = advance(advance(opened, inOrder), inOrder);
    const back = goBack(goBack(third));
    expect([on(third), on(goBack(third)), on(back), on(goBack(back))]).toEqual(['c', 'b', 'a', 'a']);
    expect(play(back, 2)).toEqual(['b', 'c']);
  });
});
