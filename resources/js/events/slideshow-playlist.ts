/** One approved photo, as GET /api/events/{ulid}/slideshow lists it. */
export interface SlideshowPhoto {
  ulid: string;
  url: string;
  uploader: string | null;
}

/**
 * What a slideshow shows and in which order. Photos that arrive while it runs
 * come next, oldest arrival first; otherwise every photo is shown once in a
 * random order before any is repeated.
 */
export interface Playlist {
  photos: ReadonlyMap<string, SlideshowPhoto>;
  /** Every photo ever listed, so one that comes back is not taken for new. */
  seen: ReadonlySet<string>;
  /** Arrived since the slideshow opened and not shown yet. */
  arrivals: readonly string[];
  /** Still to come in this round. */
  round: readonly string[];
  /** What was shown, oldest first; `position` is the one on screen. */
  history: readonly string[];
  position: number;
}

/** How far back "Previous photo" reaches. */
const HISTORY_LIMIT = 50;

export const EMPTY_PLAYLIST: Playlist = { photos: new Map(), seen: new Set(), arrivals: [], round: [], history: [], position: -1 };

export function shuffled<T>(items: readonly T[], random: () => number): T[] {
  const result = [...items];
  for (let index = result.length - 1; index > 0; index--) {
    const other = Math.floor(random() * (index + 1));
    [result[index], result[other]] = [result[other] as T, result[index] as T];
  }
  return result;
}

export function currentPhoto(playlist: Playlist): SlideshowPhoto | null {
  return playlist.photos.get(playlist.history[playlist.position] ?? '') ?? null;
}

/** The photo advance() would show, to load it ahead of time. */
export function upcomingPhoto(playlist: Playlist): SlideshowPhoto | null {
  const next = playlist.history[playlist.position + 1] ?? playlist.arrivals[0] ?? playlist.round[0];
  return playlist.photos.get(next ?? '') ?? null;
}

/** Starts a new round once the last one is used up. */
function refilled(playlist: Playlist, random: () => number): Playlist {
  if (playlist.round.length > 0) return playlist;
  const current = playlist.history[playlist.position];
  const waiting = new Set(playlist.arrivals);
  return { ...playlist, round: shuffled([...playlist.photos.keys()].filter((ulid) => ulid !== current && !waiting.has(ulid)), random) };
}

export function advance(playlist: Playlist, random: () => number = Math.random): Playlist {
  if (playlist.position < playlist.history.length - 1) return { ...playlist, position: playlist.position + 1 };
  const [arrival, ...arrivals] = playlist.arrivals;
  const [planned, ...round] = playlist.round;
  const next = arrival ?? planned;
  if (next === undefined) return playlist;
  const history = [...playlist.history, next].slice(-HISTORY_LIMIT);
  return refilled({
    ...playlist, history, position: history.length - 1,
    arrivals: arrival === undefined ? playlist.arrivals : arrivals,
    round: arrival === undefined ? round : playlist.round,
  }, random);
}

export function goBack(playlist: Playlist): Playlist {
  return playlist.position > 0 ? { ...playlist, position: playlist.position - 1 } : playlist;
}

/**
 * Takes in the latest list, newest arrival first. A photo no longer listed
 * leaves at once, from the screen as well.
 */
export function syncPlaylist(playlist: Playlist, listed: readonly SlideshowPhoto[], random: () => number = Math.random): Playlist {
  const photos = new Map(listed.map((photo) => [photo.ulid, photo]));
  const opening = playlist.seen.size === 0 && playlist.photos.size === 0;
  const added = listed.map((photo) => photo.ulid).filter((ulid) => !playlist.photos.has(ulid));
  const fresh = opening ? [] : added.filter((ulid) => !playlist.seen.has(ulid)).reverse();
  const others = opening ? added : added.filter((ulid) => playlist.seen.has(ulid));
  const listedOnly = (ulids: readonly string[]): string[] => ulids.filter((ulid) => photos.has(ulid));
  const shown = playlist.history[playlist.position];
  const removed = shown !== undefined && !photos.has(shown);
  const next: Playlist = {
    photos,
    seen: new Set([...playlist.seen, ...photos.keys()]),
    arrivals: [...listedOnly(playlist.arrivals), ...fresh],
    round: [...listedOnly(playlist.round), ...shuffled(others, random)],
    history: listedOnly(playlist.history),
    position: listedOnly(playlist.history.slice(0, playlist.position + 1)).length - 1,
  };
  // Nothing on screen yet, or what was there is gone: move on without waiting.
  return refilled(removed || next.position < 0 ? advance(refilled(next, random), random) : next, random);
}
