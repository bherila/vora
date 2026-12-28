import { ChevronLeft, ChevronRight, Maximize, Minimize, Pause, Play, WifiOff, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { advance, currentPhoto, EMPTY_PLAYLIST, goBack, type Playlist, type SlideshowPhoto, syncPlaylist, upcomingPhoto } from '@/events/slideshow-playlist';
import { readInitialData } from '@/initialData';
import { t, tc } from '@/lib/i18n';
import { EVENT_SLIDESHOW_POLL_MS, useAdaptivePolling } from '@/lib/useAdaptivePolling';
import { cn } from '@/lib/utils';
import { useScreenWakeLock } from '@/media/useScreenWakeLock';

interface SlideshowEvent {
  ulid: string;
  name: string;
}

interface SlideshowSettings {
  seconds: number;
  names: boolean;
}

const DURATIONS = [5, 8, 12, 20];
const SETTINGS_KEY = 'vora:events:slideshow';
const DEFAULT_SETTINGS: SlideshowSettings = { seconds: 8, names: true };
/** The controls and the pointer leave the screen after this long without input. */
const CONTROLS_IDLE_MS = 4_000;
/** A photo that has not loaded by then gives way to the next. */
const LOAD_TIMEOUT_MS = 20_000;
/** After a photo that cannot be shown, so an outage does not race through them all. */
const FAILED_PHOTO_MS = 2_000;
/** Matches the layers' transition, after which the photo underneath is let go. */
const FADE_MS = 1_000;

function storedSettings(): SlideshowSettings {
  try {
    const stored = JSON.parse(localStorage.getItem(SETTINGS_KEY) ?? 'null') as Partial<SlideshowSettings> | null;
    return {
      seconds: DURATIONS.includes(stored?.seconds ?? 0) ? stored!.seconds! : DEFAULT_SETTINGS.seconds,
      names: typeof stored?.names === 'boolean' ? stored.names : DEFAULT_SETTINGS.names,
    };
  } catch { return DEFAULT_SETTINGS; }
}

interface Layer {
  key: number;
  photo: SlideshowPhoto;
  state: 'loading' | 'shown' | 'failed';
}

interface PhotoLayerProps {
  layer: Layer;
  onSettled: (key: number, state: 'shown' | 'failed') => void;
}

/** One photo, whole, over a blurred copy of itself that fills a screen of another shape. */
function PhotoLayer({ layer, onSettled }: PhotoLayerProps) {
  const { photo, key, state } = layer;
  return <div aria-hidden={state !== 'shown'} className={cn('absolute inset-0 overflow-hidden bg-black transition-opacity duration-1000 motion-reduce:transition-none', state === 'shown' ? 'opacity-100' : 'opacity-0')}>
    <ProtectedImage src={photo.url} alt="" className="absolute inset-0 size-full scale-110 object-cover opacity-40 blur-3xl" />
    <ProtectedImage src={photo.url} alt={photo.uploader ? t('Photo by :name', { name: photo.uploader }) : t('Photo')}
      className="absolute inset-0 size-full object-contain" onLoad={() => onSettled(key, 'shown')} onError={() => onSettled(key, 'failed')} />
  </div>;
}

/** Whether the pointer, a key or a touch was used moments ago. */
function useRecentInput(): boolean {
  const [active, setActive] = useState(true);
  useEffect(() => {
    let timer: number | undefined;
    const wake = (): void => {
      setActive(true);
      window.clearTimeout(timer);
      timer = window.setTimeout(() => setActive(false), CONTROLS_IDLE_MS);
    };
    const inputs = ['pointermove', 'pointerdown', 'keydown', 'focusin'] as const;
    inputs.forEach((input) => window.addEventListener(input, wake));
    wake();
    return () => {
      window.clearTimeout(timer);
      inputs.forEach((input) => window.removeEventListener(input, wake));
    };
  }, []);
  return active;
}

function useFullScreen(): { supported: boolean; active: boolean; toggle: () => void } {
  const [active, setActive] = useState(() => !!document.fullscreenElement);
  useEffect(() => {
    const changed = (): void => setActive(!!document.fullscreenElement);
    document.addEventListener('fullscreenchange', changed);
    return () => document.removeEventListener('fullscreenchange', changed);
  }, []);
  const toggle = useCallback((): void => {
    if (document.fullscreenElement) void document.exitFullscreen().catch(() => undefined);
    else if (document.fullscreenEnabled) void document.documentElement.requestFullscreen().catch(() => undefined);
  }, []);
  return { supported: !!document.fullscreenEnabled, active, toggle };
}

interface EventSlideshowProps {
  event: SlideshowEvent;
}

export function EventSlideshow({ event }: EventSlideshowProps) {
  const [playlist, setPlaylist] = useState<Playlist>(EMPTY_PLAYLIST);
  const [layers, setLayers] = useState<Layer[]>([]);
  const [playing, setPlaying] = useState(true);
  const [settings, setSettings] = useState(storedSettings);
  const [loaded, setLoaded] = useState(false);
  const [failing, setFailing] = useState(false);
  const [ended, setEnded] = useState<'signed-out' | 'unavailable' | null>(null);
  // Counts the timer's runs, so it starts again when there was nothing else to show.
  const [turn, setTurn] = useState(0);
  // Counts retries after a photo that failed, which may be the only one.
  const [attempt, setAttempt] = useState(0);
  const etag = useRef<string | null>(null);
  const nextKey = useRef(0);
  const recentInput = useRecentInput();
  const fullScreen = useFullScreen();
  const wake = useScreenWakeLock(ended === null);

  const poll = useCallback(async (): Promise<void> => {
    try {
      const response = await fetch(`/api/events/${encodeURIComponent(event.ulid)}/slideshow`, {
        credentials: 'include',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(etag.current ? { 'If-None-Match': etag.current } : {}) },
      });
      if ([401, 403, 404].includes(response.status)) {
        // Access is gone: nothing stays on the screen, and polling stops.
        setEnded(response.status === 401 ? 'signed-out' : 'unavailable');
        setPlaylist(EMPTY_PLAYLIST);
        setLayers([]);
        return;
      }
      if (response.status !== 304) {
        if (!response.ok) throw new Error(response.statusText);
        const { data } = await response.json() as { data: SlideshowPhoto[] };
        etag.current = response.headers.get('ETag');
        setPlaylist((current) => syncPlaylist(current, data));
      }
      setLoaded(true);
      setFailing(false);
    } catch (error) {
      setFailing(true);
      throw error; // The poller backs off.
    }
  }, [event.ulid]);
  const { pollNow } = useAdaptivePolling({ enabled: ended === null, intervalMs: EVENT_SLIDESHOW_POLL_MS, onPoll: poll });
  useEffect(() => { pollNow(); }, [pollNow]);

  const { photos } = playlist;
  const current = currentPhoto(playlist);
  const currentUlid = current?.ulid;
  // A photo that was taken down never stays under the next one.
  useEffect(() => {
    setLayers((existing) => existing.every((layer) => photos.has(layer.photo.ulid)) ? existing : existing.filter((layer) => photos.has(layer.photo.ulid)));
  }, [photos]);
  useEffect(() => {
    const photo = photos.get(currentUlid ?? '');
    if (!photo) return;
    nextKey.current += 1;
    const layer: Layer = { key: nextKey.current, photo, state: 'loading' };
    setLayers((existing) => [...existing.filter((other) => other.state === 'shown').slice(-1), layer]);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- a poll that lists the same photo again adds no layer
  }, [currentUlid, attempt]);
  const settle = useCallback((key: number, state: 'shown' | 'failed'): void => {
    setLayers((existing) => existing.map((layer) => layer.key === key ? { ...layer, state } : layer));
  }, []);
  const top = layers.at(-1);
  const topKey = top?.key;
  const topState = top?.state;
  useEffect(() => {
    if (topState !== 'shown') return;
    const timer = window.setTimeout(() => setLayers((existing) => existing.slice(-1)), FADE_MS);
    return () => window.clearTimeout(timer);
  }, [topKey, topState]);

  useEffect(() => {
    if (!playing || topKey === undefined) return;
    const delay = topState === 'shown' ? settings.seconds * 1000 : topState === 'failed' ? FAILED_PHOTO_MS : LOAD_TIMEOUT_MS;
    const timer = window.setTimeout(() => {
      setPlaylist((existing) => advance(existing));
      setTurn((value) => value + 1);
      if (topState === 'failed') setAttempt((value) => value + 1);
    }, delay);
    return () => window.clearTimeout(timer);
  }, [playing, topKey, topState, settings.seconds, turn]);

  // Load the next photo while this one shows, so the change is immediate.
  const upcoming = topState === 'shown' ? upcomingPhoto(playlist)?.url : undefined;
  useEffect(() => {
    if (upcoming) new Image().src = upcoming;
  }, [upcoming]);

  const next = useCallback((): void => setPlaylist((existing) => advance(existing)), []);
  const previous = useCallback((): void => setPlaylist(goBack), []);
  const toggleFullScreen = fullScreen.toggle;
  useEffect(() => {
    const keydown = (key: KeyboardEvent): void => {
      if (key.altKey || key.ctrlKey || key.metaKey) return;
      // A focused control keeps its own keys.
      if ((key.target as HTMLElement | null)?.closest?.('a, button, input, select')) {
        if (key.key === ' ' || key.key === 'Enter' || (key.target as HTMLElement).closest('select')) return;
      }
      if (key.key === 'ArrowRight') next();
      else if (key.key === 'ArrowLeft') previous();
      else if (key.key === ' ') setPlaying((value) => !value);
      else if (key.key === 'f' || key.key === 'F') toggleFullScreen();
      else return;
      key.preventDefault();
    };
    window.addEventListener('keydown', keydown);
    return () => window.removeEventListener('keydown', keydown);
  }, [next, previous, toggleFullScreen]);

  const change = (values: Partial<SlideshowSettings>): void => {
    const changed = { ...settings, ...values };
    setSettings(changed);
    try { localStorage.setItem(SETTINGS_KEY, JSON.stringify(changed)); } catch { /* Per-browser convenience only. */ }
  };

  const backHref = `/events?event_ulid=${encodeURIComponent(event.ulid)}`;
  const count = photos.size;
  const visiblePhoto = layers.filter((layer) => layer.state === 'shown').at(-1)?.photo;
  // Nothing to watch, or the show is held: the controls stay.
  const controls = recentInput || !playing || count === 0;

  if (ended) {
    return <main className="flex h-dvh flex-col items-center justify-center gap-6 bg-black p-8 text-center text-white">
      <h1 className="text-3xl font-semibold">{event.name}</h1>
      <p role="alert" className="text-lg text-white/80">{ended === 'signed-out' ? t('You were signed out, so the slideshow stopped.') : t('This event is unavailable or you do not have access.')}</p>
      {ended === 'signed-out'
        ? <Button asChild size="lg"><a href={window.location.pathname}>{t('Sign in again')}</a></Button>
        : <Button asChild size="lg"><a href="/events">{t('Back to Events')}</a></Button>}
    </main>;
  }

  return <main className={cn('relative h-dvh overflow-hidden bg-black text-white', !controls && 'cursor-none')}>
    <h1 className="sr-only">{t('Slideshow of :name', { name: event.name })}</h1>
    {layers.map((layer) => <PhotoLayer key={layer.key} layer={layer} onSettled={settle} />)}

    {count === 0 && <div className="absolute inset-0 flex flex-col items-center justify-center gap-4 p-8 text-center">
      <p className="text-4xl font-semibold text-white text-balance lg:text-6xl">{event.name}</p>
      <p role="status" className="text-lg text-white/70 lg:text-2xl">{loaded ? t('Photos will appear here as soon as they are approved.') : failing ? t('Could not load the photos. Trying again…') : t('Loading photos…')}</p>
    </div>}

    {settings.names && visiblePhoto?.uploader && <p className="pointer-events-none absolute bottom-6 left-6 max-w-[80vw] truncate rounded-full bg-black/50 px-5 py-2 text-lg text-white lg:bottom-10 lg:left-10 lg:text-3xl">{visiblePhoto.uploader}</p>}
    {failing && count > 0 && <p role="status" className="absolute right-6 bottom-6 flex items-center gap-2 rounded-full bg-black/50 px-4 py-2 text-sm text-white/80"><WifiOff aria-hidden="true" className="size-4" />{t('Reconnecting…')}</p>}

    <div className={cn('absolute inset-x-0 top-0 flex flex-wrap items-center gap-x-4 gap-y-2 bg-black/70 p-4 transition-opacity motion-reduce:transition-none', controls ? 'opacity-100' : 'pointer-events-none opacity-0')}>
      <Button asChild variant="ghost" size="icon-lg"><a href={backHref} aria-label={t('Close slideshow')} title={t('Close slideshow')}><X aria-hidden="true" /></a></Button>
      <div className="min-w-0 flex-1 basis-40">
        <p className="truncate font-medium text-white">{event.name}</p>
        {count > 0 && <p className="text-sm text-white/70">{tc(':count photo|:count photos', count)}</p>}
      </div>
      <div role="group" aria-label={t('Slideshow controls')} className="flex flex-wrap items-center gap-2">
        <Button variant="ghost" size="icon-lg" aria-label={t('Previous photo')} title={t('Previous photo')} disabled={playlist.position < 1} onClick={previous}><ChevronLeft aria-hidden="true" /></Button>
        <Button variant="ghost" size="icon-lg" aria-label={playing ? t('Pause') : t('Play')} title={playing ? t('Pause') : t('Play')} onClick={() => setPlaying(!playing)}>{playing ? <Pause aria-hidden="true" /> : <Play aria-hidden="true" />}</Button>
        <Button variant="ghost" size="icon-lg" aria-label={t('Next photo')} title={t('Next photo')} disabled={count < 2} onClick={next}><ChevronRight aria-hidden="true" /></Button>
        <select aria-label={t('Time per photo')} value={settings.seconds} onChange={(input) => change({ seconds: Number(input.target.value) })} className="h-10 rounded-md border border-white/30 bg-black/60 px-2 text-sm">
          {DURATIONS.map((seconds) => <option key={seconds} value={seconds}>{tc(':count second|:count seconds', seconds)}</option>)}
        </select>
        <label className="flex h-10 items-center gap-2 px-2 text-sm"><input type="checkbox" checked={settings.names} onChange={(input) => change({ names: input.target.checked })} className="size-4 accent-primary" />{t('Show names')}</label>
        {fullScreen.supported && <Button variant="secondary" size="lg" onClick={toggleFullScreen}>{fullScreen.active ? <Minimize aria-hidden="true" /> : <Maximize aria-hidden="true" />}{fullScreen.active ? t('Exit full screen') : t('Full screen')}</Button>}
      </div>
      {(wake === 'unavailable' || wake === 'released') && <p className="basis-full text-sm text-white/70">{t('This browser can’t keep the screen on. Turn off sleep on this device before the event.')}</p>}
    </div>
  </main>;
}

const mount = document.getElementById('event-slideshow');
const slideshowEvent = mount ? readInitialData<{ slideshow?: SlideshowEvent }>().slideshow : undefined;
if (mount && slideshowEvent) createRoot(mount).render(<EventSlideshow event={slideshowEvent} />);
