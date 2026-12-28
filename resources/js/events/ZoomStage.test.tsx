import { fireEvent, render, screen } from '@testing-library/react';

import { EventMediaDialog } from '@/events/EventDialogs';
import type { EventMediaItem } from '@/events/types';
import { PHONE_LANDSCAPE_QUERY } from '@/events/ZoomStage';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/media/MediaPlayer', () => ({
  MediaPlayer: ({ item, className }: { item: { type: string; title: string }; className?: string }) => item.type === 'video'
    ? <video controls aria-label="Playback controls" />
    : <img src="/asset/display" alt={item.title} className={className} />,
}));
jest.mock('@/media/prefetch', () => ({ preloadImage: jest.fn(() => Promise.resolve()) }));
jest.mock('@/components/favorite-button', () => ({ FavoriteButton: () => <button>Favorite</button>, useFavoriteToggle: () => ({ favorited: false, busy: false, toggle: jest.fn() }) }));
jest.mock('@/library/SaveToLibraryButton', () => ({ SaveToLibraryButton: () => <button>Save to Library</button> }));

const item: EventMediaItem = { id: 12, ulid: 'media-one', character_id: null, type: 'photo', purpose: 'gallery', title: 'Gathering photo', mime_type: 'image/png', size_bytes: 5, audience: 'specific', discoverable: false, upload_status: 'ready', url: '/asset', thumbnail_url: null, video: null, interests: [], character: null, created_at: null, event: { ulid: 'event-one', name: 'Welcome' }, uploader: { id: 3, display_name: 'Alex' }, owned: false, download_url: null, favorited: false };

/** jsdom has no layout: every box is the 800×600 stage, and the image has the size given. */
function layout(natural: { width: number; height: number }): () => void {
  const scroll = new WeakMap<Element, { left: number; top: number }>();
  const position = (element: Element): { left: number; top: number } => scroll.get(element) ?? { left: 0, top: 0 };
  const stubs: [object, string, PropertyDescriptor][] = [
    [HTMLElement.prototype, 'clientWidth', { get: () => 800 }],
    [HTMLElement.prototype, 'clientHeight', { get: () => 600 }],
    [Element.prototype, 'getBoundingClientRect', { value: () => ({ left: 0, top: 0, right: 800, bottom: 600, width: 800, height: 600, x: 0, y: 0, toJSON: () => ({}) }) }],
    [Element.prototype, 'scrollLeft', { get(this: Element) { return position(this).left; }, set(this: Element, left: number) { scroll.set(this, { ...position(this), left }); } }],
    [Element.prototype, 'scrollTop', { get(this: Element) { return position(this).top; }, set(this: Element, top: number) { scroll.set(this, { ...position(this), top }); } }],
    [HTMLImageElement.prototype, 'complete', { get: () => true }],
    [HTMLImageElement.prototype, 'naturalWidth', { get: () => natural.width }],
    [HTMLImageElement.prototype, 'naturalHeight', { get: () => natural.height }],
  ];
  const saved = stubs.map(([target, name]) => [target, name, Object.getOwnPropertyDescriptor(target, name)] as const);
  for (const [target, name, descriptor] of stubs) Object.defineProperty(target, name, { configurable: true, ...descriptor });
  return () => {
    for (const [target, name, descriptor] of saved) {
      if (descriptor) Object.defineProperty(target, name, descriptor);
      else delete (target as Record<string, unknown>)[name];
    }
  };
}

// jsdom has no PointerEvent: a mouse event with the pointer's id and type.
if (typeof window.PointerEvent === 'undefined') {
  class TestPointerEvent extends MouseEvent {
    readonly pointerId: number;
    readonly pointerType: string;
    constructor(type: string, init: PointerEventInit = {}) {
      super(type, init);
      this.pointerId = init.pointerId ?? 0;
      this.pointerType = init.pointerType ?? '';
    }
  }
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: TestPointerEvent });
}

const surface = (): HTMLElement => screen.getByTestId('event-media-surface');
const fullSize = (): boolean => screen.queryByText('Full size') !== null;

describe('Full size in the Event viewer', () => {
  let restore: () => void = () => undefined;
  beforeEach(() => { localStorage.clear(); });
  afterEach(() => { restore(); });

  it('switches between fit and full size with a click, keeping the clicked point under the pointer', () => {
    restore = layout({ width: 1600, height: 1200 });
    render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} />);
    const stage = surface();
    expect(stage.className).toContain('cursor-zoom-in');
    expect(screen.getByRole('button', { name: 'View at full size' })).toHaveAttribute('aria-keyshortcuts', 'Z');
    // The 1600×1200 photo fits the 800×600 stage at half size: (200, 150) is a quarter of the way in.
    fireEvent.click(screen.getByRole('img', { name: 'Gathering photo' }), { clientX: 200, clientY: 150 });
    expect(fullSize()).toBe(true);
    expect(stage.className).toContain('cursor-zoom-out');
    expect(stage.className).toContain('overflow-auto');
    expect(stage).toHaveAttribute('tabindex', '0');
    const content = stage.firstElementChild as HTMLElement;
    expect(content.style.getPropertyValue('width')).toBe('1600px');
    expect(content.style.getPropertyValue('height')).toBe('1200px');
    expect([stage.scrollLeft, stage.scrollTop]).toEqual([200, 150]);
    // A second click, or the chip, returns to fit.
    fireEvent.click(stage, { clientX: 10, clientY: 10 });
    expect(fullSize()).toBe(false);
    expect(content.style.getPropertyValue('width')).toBe('');
    fireEvent.click(screen.getByRole('button', { name: 'View at full size' }));
    expect(fullSize()).toBe(true);
    fireEvent.click(screen.getByRole('button', { name: 'Fit the photo to the screen' }));
    expect(fullSize()).toBe(false);
  });

  it('toggles with Z, but not while typing, and Esc leaves full size before it closes the viewer', () => {
    restore = layout({ width: 1600, height: 1200 });
    const close = jest.fn();
    render(<EventMediaDialog item={{ ...item, owned: true, original_download: 'inherit' }} onClose={close} onDeleted={jest.fn()} />);
    // A form field keeps its keys: the download choice is one.
    fireEvent.click(screen.getByRole('button', { name: /^Sharing/ }));
    fireEvent.keyDown(screen.getByRole('radio', { name: /^Follow the Event/ }), { key: 'z' });
    expect(fullSize()).toBe(false);
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'z', ctrlKey: true });
    expect(fullSize()).toBe(false);
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'z' });
    expect(fullSize()).toBe(true);
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Z' });
    expect(fullSize()).toBe(false);
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'z' });
    expect(fullSize()).toBe(true);
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    expect(fullSize()).toBe(false);
    expect(close).not.toHaveBeenCalled();
    expect(screen.getByRole('dialog')).toBeInTheDocument();
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    expect(close).toHaveBeenCalledTimes(1);
  });

  it('pans instead of changing photo while zoomed, with swipes, mouse drags and arrow keys on the photo', () => {
    restore = layout({ width: 1600, height: 1200 });
    const navigate = jest.fn();
    render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} onNavigate={navigate} hasPrevious hasNext />);
    const stage = surface();
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'z' });
    fireEvent.touchStart(stage, { touches: [{ clientX: 150, clientY: 20 }] });
    fireEvent.touchEnd(stage, { changedTouches: [{ clientX: 40, clientY: 30 }] });
    fireEvent.keyDown(stage, { key: 'ArrowRight' });
    expect(navigate).not.toHaveBeenCalled();
    // A mouse drag scrolls the stage, and the click that ends it stays at full size.
    stage.scrollLeft = 400;
    stage.scrollTop = 300;
    fireEvent.pointerDown(stage, { pointerId: 1, pointerType: 'mouse', button: 0, clientX: 300, clientY: 300 });
    fireEvent.pointerMove(stage, { pointerId: 1, pointerType: 'mouse', clientX: 302, clientY: 301 });
    expect([stage.scrollLeft, stage.scrollTop]).toEqual([400, 300]);
    fireEvent.pointerMove(stage, { pointerId: 1, pointerType: 'mouse', clientX: 250, clientY: 280 });
    expect([stage.scrollLeft, stage.scrollTop]).toEqual([450, 320]);
    fireEvent.pointerUp(stage, { pointerId: 1, pointerType: 'mouse', clientX: 250, clientY: 280 });
    fireEvent.click(stage, { clientX: 250, clientY: 280 });
    expect(fullSize()).toBe(true);
    // A press without movement is still a click.
    fireEvent.pointerDown(stage, { pointerId: 2, pointerType: 'mouse', button: 0, clientX: 300, clientY: 300 });
    fireEvent.pointerUp(stage, { pointerId: 2, pointerType: 'mouse', clientX: 301, clientY: 300 });
    fireEvent.click(stage, { clientX: 301, clientY: 300 });
    expect(fullSize()).toBe(false);
    // At fit, the same swipe changes photo.
    fireEvent.touchStart(stage, { touches: [{ clientX: 150, clientY: 20 }] });
    fireEvent.touchEnd(stage, { changedTouches: [{ clientX: 40, clientY: 30 }] });
    expect(navigate).toHaveBeenCalledWith(1);
  });

  it('starts every new photo or version at fit', () => {
    restore = layout({ width: 1600, height: 1200 });
    const props = { onClose: jest.fn(), onDeleted: jest.fn() };
    const { rerender } = render(<EventMediaDialog item={item} {...props} />);
    fireEvent.click(surface(), { clientX: 400, clientY: 300 });
    expect(fullSize()).toBe(true);
    rerender(<EventMediaDialog item={{ ...item, id: 13, ulid: 'media-two', title: 'Another version' }} {...props} />);
    expect(fullSize()).toBe(false);
    expect(screen.getByRole('button', { name: 'View at full size' })).toBeInTheDocument();
    rerender(<EventMediaDialog item={item} {...props} />);
    expect(fullSize()).toBe(false);
  });

  it('leaves a photo that already fits, and phones held sideways, to the header tap', () => {
    restore = layout({ width: 400, height: 300 });
    const { unmount } = render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} />);
    const header = screen.getByRole('dialog').querySelector('header');
    expect(screen.queryByRole('button', { name: 'View at full size' })).toBeNull();
    expect(surface().className).not.toContain('cursor-zoom');
    fireEvent.click(surface());
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'z' });
    expect(fullSize()).toBe(false);
    expect(header).toHaveAttribute('data-revealed', 'true');
    unmount();
    restore();

    restore = layout({ width: 1600, height: 1200 });
    const { matchMedia } = window;
    Object.defineProperty(window, 'matchMedia', { configurable: true, value: jest.fn((query: string) => ({ matches: query === PHONE_LANDSCAPE_QUERY, addEventListener: jest.fn(), removeEventListener: jest.fn() })) });
    try {
      render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} />);
      expect(screen.queryByRole('button', { name: 'View at full size' })).toBeNull();
      fireEvent.click(surface());
      expect(fullSize()).toBe(false);
      expect(screen.getByRole('dialog').querySelector('header')).toHaveAttribute('data-revealed', 'true');
    } finally {
      Object.defineProperty(window, 'matchMedia', { configurable: true, value: matchMedia });
    }
  });

  it.each([
    ['a video', { type: 'video' as const, url: null }],
    ['a photo under organizer review', { review: { pending: true as const, review_url: '/review', rejects_copies: true, review_version: 'v1', requires_original_check: false, original_url: null, original_size_bytes: null, original_filename: 'photo.png' } }],
    ['a photo that is not ready', { upload_status: 'processing' as EventMediaItem['upload_status'] }],
  ])('has no full size for %s', (_name, change) => {
    restore = layout({ width: 1600, height: 1200 });
    render(<EventMediaDialog item={{ ...item, ...change }} onClose={jest.fn()} onDeleted={jest.fn()} />);
    expect(screen.queryByRole('button', { name: 'View at full size' })).toBeNull();
    fireEvent.click(surface());
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'z' });
    expect(fullSize()).toBe(false);
  });
});
