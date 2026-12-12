import { fireEvent, render, screen } from '@testing-library/react';

import { MediaPlayer } from '@/media/MediaPlayer';
import type { LiveStatus, MediaItem } from '@/media/types';

interface MockPlayerProps { src: string; controls?: boolean; autoPlayMuted?: boolean; onEnded?: () => void; onError?: () => void }
jest.mock('@/media/HlsVideoPlayer', () => ({
  HlsVideoPlayer: ({ src, controls = true, autoPlayMuted = false, onEnded, onError }: MockPlayerProps) => <div data-testid="clip" data-controls={String(controls)} data-muted={String(autoPlayMuted)}>
    {src}<button type="button" onClick={onEnded}>end clip</button><button type="button" onClick={onError}>fail clip</button>
  </div>,
}));

const ready: LiveStatus = { status: 'ready', master_url: '/api/media/7/live/master.m3u8', duration_ms: 2400 };
const photo: MediaItem = { id: 7, ulid: 'live', character_id: null, type: 'photo', purpose: 'event', title: 'First kiss', mime_type: 'image/jpeg', size_bytes: 5, audience: 'everyone', discoverable: false, upload_status: 'ready', url: '/photo.jpg', thumbnail_url: null, video: null, live: ready, interests: [], character: null, created_at: null };

function reducedMotion(matches: boolean): void {
  Object.defineProperty(window, 'matchMedia', { configurable: true, value: jest.fn(() => ({ matches })) });
}
const live = (): HTMLElement => screen.getByRole('button', { name: /^LIVE/ });

// jsdom has no PointerEvent; without one, pointerType would be undefined.
beforeAll(() => {
  if (typeof window.PointerEvent === 'function') return;
  class PointerEventPolyfill extends MouseEvent {
    readonly pointerType: string;
    constructor(type: string, init: PointerEventInit = {}) { super(type, init); this.pointerType = init.pointerType ?? ''; }
  }
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: PointerEventPolyfill });
});

describe('Live Photo viewer', () => {
  beforeEach(() => reducedMotion(false));

  it('shows the still, and plays the muted clip from the LIVE button until it ends', () => {
    render(<MediaPlayer item={photo} />);
    expect(screen.getByRole('img', { name: 'First kiss' })).toBeInTheDocument();
    expect(screen.queryByTestId('clip')).toBeNull();

    fireEvent.click(live());
    expect(screen.getByTestId('clip')).toHaveTextContent(ready.master_url!);
    expect(screen.getByTestId('clip')).toHaveAttribute('data-controls', 'false');
    expect(screen.getByTestId('clip')).toHaveAttribute('data-muted', 'true');
    expect(live()).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('img', { name: 'First kiss' })).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'end clip' }));
    expect(screen.queryByTestId('clip')).toBeNull();
    expect(live()).toHaveAttribute('aria-pressed', 'false');
  });

  it('plays while a mouse hovers, unless the viewer prefers reduced motion', () => {
    const { container, unmount } = render(<MediaPlayer item={photo} />);
    const frame = container.firstElementChild!;
    fireEvent.pointerOver(frame, { pointerType: 'mouse' });
    expect(screen.getByTestId('clip')).toBeInTheDocument();
    fireEvent.pointerOut(frame, { pointerType: 'mouse', relatedTarget: document.body });
    expect(screen.queryByTestId('clip')).toBeNull();
    unmount();

    reducedMotion(true);
    const again = render(<MediaPlayer item={photo} />);
    fireEvent.pointerOver(again.container.firstElementChild!, { pointerType: 'mouse' });
    expect(screen.queryByTestId('clip')).toBeNull();
    fireEvent.click(live());
    expect(screen.getByTestId('clip')).toBeInTheDocument();
  });

  it('plays while a touch presses the photo', () => {
    render(<MediaPlayer item={photo} />);
    const still = screen.getByRole('img', { name: 'First kiss' });
    fireEvent.pointerDown(still, { pointerType: 'touch' });
    expect(screen.getByTestId('clip')).toBeInTheDocument();
    fireEvent.pointerUp(still, { pointerType: 'touch' });
    expect(screen.queryByTestId('clip')).toBeNull();
    // Pressing the LIVE button is a tap, not a hold.
    fireEvent.pointerDown(live(), { pointerType: 'touch' });
    expect(screen.queryByTestId('clip')).toBeNull();
    // A mouse button press is not a hold: hover already plays for a mouse.
    fireEvent.pointerDown(still, { pointerType: 'mouse' });
    fireEvent.pointerUp(still, { pointerType: 'mouse' });
    expect(screen.queryByTestId('clip')).toBeNull();
  });

  it('keeps the still alone while the clip is prepared or after it fails', () => {
    const { rerender } = render(<MediaPlayer item={{ ...photo, live: { status: 'processing', master_url: null, duration_ms: 2400 } }} />);
    expect(live()).toBeDisabled();
    expect(live()).toHaveAttribute('title', expect.stringMatching(/being prepared/));

    rerender(<MediaPlayer item={photo} />);
    fireEvent.click(live());
    fireEvent.click(screen.getByRole('button', { name: 'fail clip' }));
    expect(screen.queryByTestId('clip')).toBeNull();
    expect(live()).toBeDisabled();
    expect(screen.getByRole('img', { name: 'First kiss' })).toBeInTheDocument();
  });

  it('shows an ordinary photo without a LIVE control', () => {
    render(<MediaPlayer item={{ ...photo, live: null }} />);
    expect(screen.queryByRole('button', { name: /^LIVE/ })).toBeNull();
  });
});
