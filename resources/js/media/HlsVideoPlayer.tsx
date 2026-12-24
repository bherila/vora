import { useEffect, useRef, useState } from 'react';

import { t } from '@/lib/i18n';
import { PreviewControls } from '@/media/PreviewControls';
import type { VideoChapter } from '@/media/types';
import { VideoPlayback } from '@/media/videoPlayback';
import { safeSameOriginUrl } from '@/security/dom-url';

interface HlsVideoPlayerProps {
  /** App-relative URL of the HLS master playlist proxy (`…/hls/master.m3u8`). */
  src: string;
  className?: string | undefined;
  /**
   * Called when HLS playback fails unrecoverably (manifest/segment 404, stale
   * mapping, transient failure, or no HLS/MSE support). Lets the parent mark
   * the stream unavailable without falling back to the original video file.
   */
  onError?: (() => void) | undefined;
  /**
   * Receives a playback controller once a stream is attached, and null when it
   * is torn down (source change, failure, or unmount).
   */
  onPlayback?: ((playback: VideoPlayback | null) => void) | undefined;
  /** Exact frame rate from the server, used for frame stepping when known. */
  frameRate?: number | null | undefined;
  /** Same-origin WebVTT chapters track, for players that show chapter tracks. */
  chaptersTrackSrc?: string | null | undefined;
  thumbnailsUrl?: string | null | undefined;
  chapters?: readonly VideoChapter[] | undefined;
  /** Show the browser's controls (default). A Live Photo's clip plays without them. */
  controls?: boolean | undefined;
  /** Muted autoplay, for a clip that plays on hover or press. */
  autoPlayMuted?: boolean | undefined;
  onEnded?: (() => void) | undefined;
}

/**
 * Loads hls.js on demand and prefers its Media Source Extensions playback,
 * using native HLS when MSE is unavailable. `src` points at the authenticated
 * playback proxy, which serves manifests and redirects segments to signed URLs.
 */
export function HlsVideoPlayer({ src, className, onError, onPlayback, frameRate = null, chaptersTrackSrc = null, chapters = [], thumbnailsUrl, controls = true, autoPlayMuted = false, onEnded }: HlsVideoPlayerProps) {
  const [attached, setAttached] = useState<{ src: string; playback: VideoPlayback } | null>(null);
  const videoRef = useRef<HTMLVideoElement>(null);
  // Hold the latest callbacks so a fresh identity each render doesn't tear down
  // and re-attach the player.
  const onErrorRef = useRef(onError);
  const onPlaybackRef = useRef(onPlayback);
  const frameRateRef = useRef(frameRate);
  useEffect(() => {
    onErrorRef.current = onError;
    onPlaybackRef.current = onPlayback;
    frameRateRef.current = frameRate;
  });

  useEffect(() => {
    const video = videoRef.current;
    if (!video) {
      return;
    }

    const safeSource = safeSameOriginUrl(src);
    if (safeSource === null) {
      onErrorRef.current?.();
      return;
    }

    let stopped = false;
    let cleanup: (() => void) | undefined;
    let playback: VideoPlayback | null = null;
    const publish = (next: VideoPlayback): void => {
      playback = next;
      setAttached({ src, playback: next });
      onPlaybackRef.current?.(next);
    };
    const stop = (): void => {
      stopped = true;
      cleanup?.();
      cleanup = undefined;
      if (playback !== null) {
        playback.dispose();
        playback = null;
        setAttached(null);
        onPlaybackRef.current?.(null);
      }
    };
    const fail = (): void => {
      if (!stopped) {
        stop();
        onErrorRef.current?.();
      }
    };

    // WebKit can leave a muted clip paused after the asynchronous HLS attach.
    // Try only at first readiness, never after a subsequent pause or stall.
    const startClip = (): void => {
      if (!stopped && video.paused && video.muted) void video.play().catch(fail);
    };
    if (autoPlayMuted) video.addEventListener('canplay', startClip, { once: true });

    void import('hls.js').then(({ default: Hls }) => {
      if (stopped) {
        return;
      }
      // Chromium can report native HLS support yet fail on valid streams.
      // Keep the hls.js-recommended MSE preference when loading it on demand.
      if (Hls.isSupported()) {
        const hls = new Hls({ enableWorker: true });
        cleanup = () => hls.destroy();
        hls.on(Hls.Events.ERROR, (_event, data) => {
          if (data.fatal) {
            fail();
          }
        });
        hls.loadSource(safeSource);
        if (!stopped) {
          hls.attachMedia(video);
          publish(new VideoPlayback(video, hls, frameRateRef.current));
        }
        return;
      }

      if (video.canPlayType('application/vnd.apple.mpegurl')) {
        video.addEventListener('error', fail);
        cleanup = () => video.removeEventListener('error', fail);
        video.src = safeSource;
        publish(new VideoPlayback(video, null, frameRateRef.current));
        return;
      }
      fail();
    }).catch(fail);

    return () => {
      video.removeEventListener('canplay', startClip);
      stop();
    };
  }, [src, autoPlayMuted]);

  const trackSrc = chaptersTrackSrc === null ? null : safeSameOriginUrl(chaptersTrackSrc);

  const preview = controls && thumbnailsUrl ? safeSameOriginUrl(thumbnailsUrl) : null;

  return (
    <div className={preview ? 'relative h-full w-full min-w-0 max-h-full bg-black fullscreen:flex fullscreen:items-center fullscreen:[&_video]:max-h-full' : 'contents'}>
      <video ref={videoRef} controls={controls} playsInline className={className}
        {...(autoPlayMuted ? { autoPlay: true, muted: true } : {})} onEnded={onEnded}>
        {trackSrc !== null && <track kind="chapters" src={trackSrc} srcLang="en" label={t('Chapters')} default />}
      </video>
      {preview && attached?.src === src && <PreviewControls key={preview} playback={attached.playback} track={preview} chapters={chapters} />}
    </div>
  );
}
