import { act, fireEvent, render, waitFor } from '@testing-library/react';
import Hls from 'hls.js';

import { HlsVideoPlayer } from '@/media/HlsVideoPlayer';
import { VideoPlayback } from '@/media/videoPlayback';

jest.mock('hls.js', () => ({
  __esModule: true,
  default: Object.assign(jest.fn().mockImplementation(() => ({
    on: jest.fn(), loadSource: jest.fn(), attachMedia: jest.fn(), destroy: jest.fn(),
  })), { isSupported: jest.fn(), Events: { ERROR: 'hlsError' } }),
}));

interface HlsDouble {
  on: jest.Mock;
  loadSource: jest.Mock;
  attachMedia: jest.Mock;
  destroy: jest.Mock;
}

function hlsInstance(index = 0): HlsDouble {
  return jest.mocked(Hls).mock.results[index]?.value as HlsDouble;
}

describe('HlsVideoPlayer', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    jest.mocked(Hls.isSupported).mockReturnValue(false);
    jest.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('probably');
  });

  afterEach(() => {
    jest.restoreAllMocks();
  });

  it('starts a muted Live clip once when WebKit leaves autoplay paused at canplay', async () => {
    const play = jest.spyOn(HTMLMediaElement.prototype, 'play').mockResolvedValue(undefined);
    const { container } = render(<HlsVideoPlayer src="/api/library/items/one/live/master.m3u8" controls={false} autoPlayMuted />);
    const video = container.querySelector('video')!;
    await waitFor(() => expect(video).toHaveAttribute('src', 'http://localhost/api/library/items/one/live/master.m3u8'));
    expect(video.muted).toBe(true);
    fireEvent.canPlay(video);
    fireEvent.canPlay(video);
    expect(play).toHaveBeenCalledTimes(1);
  });

  it('loads hls.js on demand and prefers MSE when native HLS also claims support', async () => {
    jest.mocked(Hls.isSupported).mockReturnValue(true);
    const { container } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" />);
    const video = container.querySelector('video');

    expect(Hls).not.toHaveBeenCalled();
    await waitFor(() => expect(Hls).toHaveBeenCalledWith({ enableWorker: true }));
    expect(hlsInstance().loadSource).toHaveBeenCalledWith('http://localhost/api/media/7/hls/master.m3u8');
    expect(hlsInstance().attachMedia).toHaveBeenCalledWith(video);
    expect(video).not.toHaveAttribute('src');
  });

  it('uses native HLS when MSE is unavailable and removes its error listener on unmount', async () => {
    const onError = jest.fn();
    const { container, unmount } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onError={onError} />);
    const video = container.querySelector('video')!;

    await waitFor(() => expect(video).toHaveAttribute('src', 'http://localhost/api/media/7/hls/master.m3u8'));
    expect(Hls).not.toHaveBeenCalled();
    fireEvent.error(video);
    expect(onError).toHaveBeenCalledTimes(1);
    unmount();
    fireEvent.error(video);
    expect(onError).toHaveBeenCalledTimes(1);
  });

  it('reports only fatal hls.js errors and destroys its instance exactly once', async () => {
    jest.mocked(Hls.isSupported).mockReturnValue(true);
    const onError = jest.fn();
    const { unmount } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onError={onError} />);
    await waitFor(() => expect(Hls).toHaveBeenCalledTimes(1));
    const instance = hlsInstance();
    const [event, report] = instance.on.mock.calls[0] as [string, (event: string, data: { fatal: boolean }) => void];

    expect(event).toBe(Hls.Events.ERROR);
    report(event, { fatal: false });
    expect(onError).not.toHaveBeenCalled();
    act(() => report(event, { fatal: true }));
    expect(onError).toHaveBeenCalledTimes(1);
    expect(instance.destroy).toHaveBeenCalledTimes(1);
    act(() => report(event, { fatal: true }));
    expect(onError).toHaveBeenCalledTimes(1);
    unmount();
    expect(instance.destroy).toHaveBeenCalledTimes(1);
  });

  it('reports unavailable playback when neither MSE nor native HLS is supported', async () => {
    jest.mocked(HTMLMediaElement.prototype.canPlayType).mockReturnValue('');
    const onError = jest.fn();
    const { container } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onError={onError} />);

    await waitFor(() => expect(onError).toHaveBeenCalledTimes(1));
    expect(container.querySelector('video')).not.toHaveAttribute('src');
    expect(Hls).not.toHaveBeenCalled();
  });

  it('does not initialize or report an error when unmounted before the import settles', async () => {
    jest.mocked(Hls.isSupported).mockReturnValue(true);
    const onError = jest.fn();
    const { unmount } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onError={onError} />);
    unmount();
    await act(async () => { await Promise.resolve(); });

    expect(Hls).not.toHaveBeenCalled();
    expect(onError).not.toHaveBeenCalled();
  });

  it('destroys a partially initialized lazy player when loading its source throws', async () => {
    jest.mocked(Hls.isSupported).mockReturnValue(true);
    const broken: HlsDouble = {
      on: jest.fn(), attachMedia: jest.fn(), destroy: jest.fn(),
      loadSource: jest.fn(() => { throw new Error('Source initialization failed'); }),
    };
    // The test double implements only the Hls methods used by the component.
    jest.mocked(Hls).mockImplementationOnce(() => broken as unknown as Hls);
    const onError = jest.fn();
    const { unmount } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onError={onError} />);
    await waitFor(() => expect(onError).toHaveBeenCalledTimes(1));

    expect(broken.attachMedia).not.toHaveBeenCalled();
    expect(broken.destroy).toHaveBeenCalledTimes(1);
    unmount();
    expect(broken.destroy).toHaveBeenCalledTimes(1);
  });

  it('ignores old instance errors after changing the source and cleans up the replacement', async () => {
    jest.mocked(Hls.isSupported).mockReturnValue(true);
    const onError = jest.fn();
    const { rerender, unmount } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onError={onError} />);
    await waitFor(() => expect(Hls).toHaveBeenCalledTimes(1));
    const first = hlsInstance();
    const [event, report] = first.on.mock.calls[0] as [string, (event: string, data: { fatal: boolean }) => void];
    rerender(<HlsVideoPlayer src="/api/media/8/hls/master.m3u8" onError={onError} />);
    await waitFor(() => expect(Hls).toHaveBeenCalledTimes(2));

    expect(first.destroy).toHaveBeenCalledTimes(1);
    expect(hlsInstance(1).loadSource).toHaveBeenCalledWith('http://localhost/api/media/8/hls/master.m3u8');
    act(() => report(event, { fatal: true }));
    expect(onError).not.toHaveBeenCalled();
    unmount();
    expect(hlsInstance(1).destroy).toHaveBeenCalledTimes(1);
  });

  it('publishes a playback controller while attached and withdraws it on teardown', async () => {
    jest.mocked(Hls.isSupported).mockReturnValue(true);
    const onPlayback = jest.fn();
    const { container, rerender, unmount } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onPlayback={onPlayback} />);
    await waitFor(() => expect(onPlayback).toHaveBeenCalledTimes(1));
    const first = onPlayback.mock.calls[0]?.[0] as VideoPlayback;

    expect(first).toBeInstanceOf(VideoPlayback);
    expect(first.video).toBe(container.querySelector('video'));

    rerender(<HlsVideoPlayer src="/api/media/8/hls/master.m3u8" onPlayback={onPlayback} />);
    await waitFor(() => expect(onPlayback).toHaveBeenCalledTimes(3));
    expect(onPlayback.mock.calls[1]?.[0]).toBeNull();
    expect(onPlayback.mock.calls[2]?.[0]).toBeInstanceOf(VideoPlayback);

    unmount();
    expect(onPlayback).toHaveBeenLastCalledWith(null);
  });

  it('publishes a controller for native HLS and withdraws it on a playback error', async () => {
    const onPlayback = jest.fn();
    const { container } = render(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onPlayback={onPlayback} onError={jest.fn()} />);
    await waitFor(() => expect(onPlayback).toHaveBeenCalledWith(expect.any(VideoPlayback)));

    fireEvent.error(container.querySelector('video')!);
    expect(onPlayback).toHaveBeenLastCalledWith(null);
  });

  it('attaches a same-origin chapters track and passes the frame rate to the controller', async () => {
    const onPlayback = jest.fn();
    const { container, rerender } = render(
      <HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onPlayback={onPlayback} frameRate={25} chaptersTrackSrc="/api/media/by-ulid/01V/chapters.vtt?v=1" />,
    );
    await waitFor(() => expect(onPlayback).toHaveBeenCalledWith(expect.any(VideoPlayback)));

    const track = container.querySelector('track');
    expect(track).toHaveAttribute('kind', 'chapters');
    expect(track).toHaveAttribute('src', 'http://localhost/api/media/by-ulid/01V/chapters.vtt?v=1');
    const playback = onPlayback.mock.calls[0]?.[0] as VideoPlayback;
    expect(playback.frameRate()).toBe(25);

    rerender(<HlsVideoPlayer src="/api/media/7/hls/master.m3u8" onPlayback={onPlayback} chaptersTrackSrc="https://other.invalid/x.vtt" />);
    expect(container.querySelector('track')).toBeNull();
  });

  it.each(['javascript:alert(1)', 'https://other.invalid/master.m3u8'])('rejects unsafe manifest %s before either playback path', async (source) => {
    jest.mocked(Hls.isSupported).mockReturnValue(true);
    const onError = jest.fn();
    const { container } = render(<HlsVideoPlayer src={source} onError={onError} />);

    expect(container.querySelector('video')).not.toHaveAttribute('src');
    expect(Hls).not.toHaveBeenCalled();
    await waitFor(() => expect(onError).toHaveBeenCalledTimes(1));
  });
});

describe('timeline previews', () => {
  const src = '/api/media/7/hls/master.m3u8';
  const thumbnailsUrl = '/api/media/7/hls/trickplay/thumbnails.vtt';
  const track = 'WEBVTT\n\n00:00:00.000 --> 00:01:00.000\n/api/media/7/hls/trickplay/sprite-0.jpg#xywh=0,0,160,90';
  const fetch = jest.fn();
  const original = window.fetch;

  beforeEach(() => {
    jest.mocked(Hls.isSupported).mockReturnValue(false);
    jest.spyOn(HTMLMediaElement.prototype, 'canPlayType').mockReturnValue('probably');
    jest.spyOn(HTMLMediaElement.prototype, 'duration', 'get').mockReturnValue(60);
    window.fetch = fetch.mockReset().mockResolvedValue({ ok: true, text: async () => track });
  });
  afterEach(() => {
    jest.restoreAllMocks();
    window.fetch = original;
    Reflect.deleteProperty(navigator, 'connection');
  });

  it('replaces native controls once, seeks with the keyboard and waits for hover to load sprites', async () => {
    const { container, findByRole } = render(<HlsVideoPlayer src={src} thumbnailsUrl={thumbnailsUrl} />);
    const slider = await findByRole('slider', { name: 'Seek' });
    const video = container.querySelector('video')!;
    expect(video.controls).toBe(false);
    expect(container.querySelector('img')).toBeNull();
    for (const [key, position] of [['ArrowRight', 5], ['PageUp', 11], ['PageDown', 5], ['ArrowLeft', 0], ['End', 60], ['Home', 0]] as const) {
      fireEvent.keyDown(slider, { key });
      expect(video.currentTime).toBe(position);
      expect(slider).toHaveAttribute('aria-valuenow', String(position));
    }
    expect(slider).toHaveAttribute('aria-valuetext', '0:00 of 1:00');
    expect(fetch).toHaveBeenCalledTimes(1);
  });

  it('fits a shallow player, previews a touch drag without seeking, and restores controls after sprite failure', async () => {
    jest.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (this: HTMLElement) {
      const top = this.role === 'slider' || this.getAttribute('role') === 'slider' ? 85 : 0;
      return { top, left: 0, x: 0, y: top, width: 300, height: 36, right: 300, bottom: top + 36, toJSON: () => ({}) };
    });
    const { container, findByRole, getByTestId } = render(
      <HlsVideoPlayer src={src} thumbnailsUrl={thumbnailsUrl} chapters={[{ start_ms: 0, title: 'Opening' }]} />,
    );
    const slider = await findByRole('slider', { name: 'Seek' });
    slider.setPointerCapture = jest.fn();
    const video = container.querySelector('video')!;
    function touch(type: string, clientX: number) {
      const event = new MouseEvent(type, { clientX, bubbles: true });
      Object.assign(event, { pointerId: 1, pointerType: 'touch' });
      fireEvent(slider, event);
    }
    touch('pointerdown', 50);
    touch('pointermove', 150);
    expect(getByTestId('seek-preview')).toHaveTextContent('Opening');
    expect(getByTestId('seek-preview')).toHaveTextContent('0:30');
    expect(container.querySelector('img')?.parentElement?.style.height).toBe('57px');
    expect(video.currentTime).toBe(0);
    touch('pointerup', 150);
    expect(video.currentTime).toBe(30);
    touch('pointerdown', 50);
    fireEvent.error(container.querySelector('img')!);
    expect(video.controls).toBe(true);
    expect(slider).not.toBeInTheDocument();
  });

  it('fades only during playback, waking on movement or tap and holding during a drag', async () => {
    const paused = jest.spyOn(HTMLMediaElement.prototype, 'paused', 'get').mockReturnValue(true);
    const { container, findByRole } = render(<HlsVideoPlayer src={src} thumbnailsUrl={thumbnailsUrl} />);
    const slider = await findByRole('slider', { name: 'Seek' });
    const controls = slider.parentElement;
    const video = container.querySelector('video')!;
    const wait = () => act(() => { jest.advanceTimersByTime(3000); });
    jest.useFakeTimers();
    try {
      paused.mockReturnValue(false);
      fireEvent.play(video);
      wait();
      expect(controls).toHaveClass('opacity-0');
      fireEvent.pointerMove(video);
      expect(controls).not.toHaveClass('opacity-0');
      wait();
      expect(controls).toHaveClass('opacity-0');
      fireEvent.pointerUp(video);
      expect(controls).not.toHaveClass('opacity-0');
      slider.setPointerCapture = jest.fn();
      fireEvent(slider, Object.assign(new MouseEvent('pointerdown', { bubbles: true }), { pointerId: 1 }));
      wait();
      expect(controls).not.toHaveClass('opacity-0');
      fireEvent.pointerCancel(slider);
      paused.mockReturnValue(true);
      fireEvent.pause(video);
      wait();
      expect(controls).not.toHaveClass('opacity-0');
    } finally {
      jest.useRealTimers();
    }
  });

  it.each([{ saveData: true }, { effectiveType: '2g' }])('keeps native controls without requests on %j', async connection => {
    Object.defineProperty(navigator, 'connection', { value: connection, configurable: true });
    const { container } = render(<HlsVideoPlayer src={src} thumbnailsUrl={thumbnailsUrl} />);
    const video = container.querySelector('video')!;
    await act(async () => { await Promise.resolve(); });
    expect(video).toHaveAttribute('src');
    expect(video.controls).toBe(true);
    expect(fetch).not.toHaveBeenCalled();
  });

  it('keeps browser controls when the track fails and never loads previews for Live Photos', async () => {
    fetch.mockRejectedValueOnce(new Error('missing'));
    const { container, rerender } = render(<HlsVideoPlayer src={src} thumbnailsUrl={thumbnailsUrl} />);
    await waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
    expect(container.querySelector('video')!.controls).toBe(true);
    rerender(<HlsVideoPlayer src="/live/master.m3u8" thumbnailsUrl="/live/trickplay/thumbnails.vtt" controls={false} />);
    await waitFor(() => expect(container.querySelector('video')).toHaveAttribute('src', 'http://localhost/live/master.m3u8'));
    expect(container.querySelector('video')!.controls).toBe(false);
    expect(fetch).toHaveBeenCalledTimes(1);
  });
});
