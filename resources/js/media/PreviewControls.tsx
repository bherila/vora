import { Maximize, Pause, Play, Volume2, VolumeX } from 'lucide-react';
import { type KeyboardEvent, type PointerEvent, useEffect, useLayoutEffect, useRef, useState } from 'react';

import { t } from '@/lib/i18n';
import { chapterIndexAt } from '@/media/chapters';
import { prefetchAllowed } from '@/media/prefetch';
import { cueAt, parseThumbnails, type ThumbnailCue, tooltipLeft } from '@/media/trickplay';
import type { VideoChapter } from '@/media/types';
import { usePlaybackState, type VideoPlayback } from '@/media/videoPlayback';
import { formatClock } from '@/media/videoTime';

interface PreviewControlsProps {
  playback: VideoPlayback;
  track: string;
  chapters: readonly VideoChapter[];
}

/** Keep native controls until both the optional track and a seekable duration exist. */
export function PreviewControls({ playback, track, chapters }: PreviewControlsProps) {
  const { video } = playback;
  const { time, duration, paused } = usePlaybackState(playback);
  const [cues, setCues] = useState<ThumbnailCue[]>([]);
  const [preview, setPreview] = useState<number | null>(null);
  const [pointer, setPointer] = useState<number | null>(null);
  const slider = useRef<HTMLDivElement>(null);
  const [room, setRoom] = useState({ width: 0, height: 0 });
  const [idle, setIdle] = useState(false);
  const [hovering, setHovering] = useState(false);
  const revealOnly = useRef(false);
  const [volume, setVolume] = useState(video.muted ? 0 : video.volume);
  const ready = cues.length > 0 && Number.isFinite(duration) && duration > 0;

  useEffect(() => {
    if (!prefetchAllowed()) return;
    const controller = new AbortController();
    void fetch(track, { signal: controller.signal, mode: 'same-origin', redirect: 'error' })
      .then(async response => response.ok ? parseThumbnails(await response.text(), track) : [])
      .then(parsed => { if (!controller.signal.aborted) setCues(parsed); })
      .catch(() => { /* Missing or inaccessible track: stay native. */ });
    return () => controller.abort();
  }, [track]);

  const fallback = () => setCues([]);
  const toggle = () => {
    if (video.paused) void video.play().catch(fallback);
    else video.pause();
  };

  useLayoutEffect(() => {
    if (!ready) return;
    const updateVolume = () => setVolume(video.muted ? 0 : video.volume);
    updateVolume();
    const detach = playback.attachPreviewControls();
    video.addEventListener('volumechange', updateVolume);
    return () => {
      detach();
      video.removeEventListener('volumechange', updateVolume);
    };
  }, [ready, video, playback]);

  useLayoutEffect(() => {
    const bar = slider.current;
    const player = video.parentElement;
    if (!bar || !player || !ready) return;
    const measure = () => {
      setRoom({ width: bar.clientWidth, height: bar.getBoundingClientRect().top - player.getBoundingClientRect().top });
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(measure);
    observer.observe(player);
    return () => observer.disconnect();
  }, [ready, video]);

  // Fade the overlay during playback without hiding it from keyboard users.
  useEffect(() => {
    const player = video.parentElement;
    if (!player || !ready || paused) return;
    let timer: number;
    function wake() {
      setIdle(false);
      window.clearTimeout(timer);
      timer = window.setTimeout(() => setIdle(true), 2500);
    }
    wake();
    player.addEventListener('pointermove', wake);
    player.addEventListener('pointerup', wake);
    return () => {
      window.clearTimeout(timer);
      player.removeEventListener('pointermove', wake);
      player.removeEventListener('pointerup', wake);
    };
  }, [ready, video, paused]);

  if (!ready) return null;
  const hidden = idle && !paused && !hovering && preview === null;
  const position = Math.min(duration, Math.max(0, time));
  const shown = pointer !== null && preview !== null ? preview : position;
  const cue = preview === null ? undefined : cueAt(cues, preview);
  // The timestamp and optional chapter share a single line below the tile.
  const tileHeight = Math.max(0, Math.min(100, room.height - 28));
  const scale = cue ? Math.min(1, tileHeight / cue.height) : 1;
  const chapter = preview === null ? undefined : chapters[chapterIndexAt(chapters, preview)];
  const at = (event: PointerEvent<HTMLDivElement>) => {
    const rect = event.currentTarget.getBoundingClientRect();
    return Math.min(1, Math.max(0, (event.clientX - rect.left) / Math.max(1, rect.width))) * duration;
  };
  function reset() {
    setPointer(null);
    setPreview(null);
  }
  function seekByKey(event: KeyboardEvent) {
    const targets: Record<string, number> = {
      Home: 0, End: duration,
      ArrowLeft: position - 5, ArrowRight: position + 5,
      ArrowDown: position - 5, ArrowUp: position + 5,
      PageDown: position - duration / 10, PageUp: position + duration / 10,
    };
    const target = targets[event.key];
    if (target === undefined) return;
    event.preventDefault();
    event.stopPropagation();
    playback.seek(target);
    reset();
  }
  function fullscreen() {
    const container = video.parentElement;
    if (document.fullscreenElement) void document.exitFullscreen().catch(fallback);
    else if (container?.requestFullscreen) void container.requestFullscreen().catch(fallback);
    else if ('webkitEnterFullscreen' in video && typeof video.webkitEnterFullscreen === 'function') video.webkitEnterFullscreen();
    else fallback();
  }
  return (
    <div data-video-controls="" className="absolute inset-0 flex flex-col justify-end text-white">
      <button type="button" aria-label={paused ? t('Play video') : t('Pause video')} tabIndex={-1}
        className="flex min-h-0 grow items-center justify-center"
        onPointerDown={event => { revealOnly.current = hidden && event.pointerType === 'touch'; }}
        onClick={event => {
          if (!revealOnly.current || event.detail === 0) toggle();
          revealOnly.current = false;
        }}>
        {paused && <Play className="size-14 rounded-full bg-black/60 p-3" />}
      </button>
      <div
        onPointerEnter={event => { if (event.pointerType === 'mouse') setHovering(true); }}
        onPointerLeave={() => setHovering(false)}
        className={`relative bg-gradient-to-t from-black via-black/80 to-transparent pt-2 transition-opacity has-[:focus-visible]:opacity-100 ${hidden ? 'pointer-events-none opacity-0' : ''}`}>
        <div ref={slider} role="slider" tabIndex={0} aria-label={t('Seek')} aria-valuemin={0} aria-valuemax={duration}
          aria-valuenow={shown} aria-valuetext={t(':shown of :duration', { shown: formatClock(shown), duration: formatClock(duration) })}
          className="relative flex h-9 touch-none cursor-pointer items-center select-none focus-visible:outline-2 focus-visible:-outline-offset-2"
          onKeyDown={seekByKey}
          onPointerDown={event => {
            if (event.button !== 0 || pointer !== null) return;
            event.currentTarget.setPointerCapture(event.pointerId);
            setPointer(event.pointerId);
            setPreview(at(event));
          }}
          onPointerMove={event => {
            if (pointer === event.pointerId || (pointer === null && event.pointerType === 'mouse')) {
              setPreview(at(event));
            }
          }}
          onPointerLeave={() => { if (pointer === null) reset(); }}
          onPointerCancel={reset} onLostPointerCapture={reset}
          onPointerUp={event => {
            if (pointer !== event.pointerId) return;
            playback.seek(at(event));
            reset();
          }}>
          <div className="h-3 w-full overflow-hidden border-y-4 border-transparent bg-white/40 bg-clip-padding">
            <div className="relative h-full bg-white" ref={el => { if (el) el.style.width = (shown / duration * 100) + '%'; }}>
              <span className="absolute top-1/2 right-0 size-3 -translate-y-1/2 translate-x-1/2 rounded-full bg-white" />
            </div>
          </div>
          {preview !== null && cue && tileHeight > 0 && prefetchAllowed() && (
            <div aria-hidden="true" data-testid="seek-preview"
              className="pointer-events-none absolute bottom-full flex w-42 max-w-full flex-col items-center rounded-md bg-black/95 p-1 text-xs shadow-lg"
              ref={el => {
                if (el) el.style.left = tooltipLeft(preview / duration * room.width, room.width, el.offsetWidth) + 'px';
              }}>
              <div className="overflow-hidden rounded-sm" ref={el => {
                if (!el) return;
                el.style.width = (cue.width * scale) + 'px';
                el.style.height = (cue.height * scale) + 'px';
              }}>
                <img alt="" src={cue.sprite} className="max-w-none origin-top-left" onError={fallback}
                  ref={el => { if (el) el.style.transform = 'scale(' + scale + ') translate(-' + cue.x + 'px,-' + cue.y + 'px)'; }} />
              </div>
              <div className="flex w-full justify-center gap-2 pt-0.5">
                {chapter && <span className="truncate">{chapter.title}</span>}
                <span className="shrink-0 font-medium tabular-nums">{formatClock(preview)}</span>
              </div>
            </div>
          )}
        </div>
        <div className="flex items-center px-1 pb-1 text-xs tabular-nums [&_button]:p-2.5 [&_svg]:size-5">
          <button type="button" aria-label={paused ? t('Play') : t('Pause')} onClick={toggle}>{paused ? <Play /> : <Pause />}</button>
          <button type="button" aria-label={volume ? t('Mute sound') : t('Unmute sound')} onClick={() => playback.toggleMute()}>{volume ? <Volume2 /> : <VolumeX />}</button>
          <input className="mr-3 hidden w-20 accent-white md:block" type="range" min="0" max="1" step="0.01" value={volume} aria-label={t('Volume')}
            onChange={event => playback.setVolume(event.target.valueAsNumber)} />
          <span className="min-w-0 grow truncate">{formatClock(shown)} / {formatClock(duration)}</span>
          <button type="button" aria-label={t('Toggle fullscreen')} onClick={fullscreen}><Maximize /></button>
        </div>
      </div>
    </div>
  );
}
