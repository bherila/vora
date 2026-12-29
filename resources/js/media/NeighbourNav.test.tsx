import { fireEvent, render, screen } from '@testing-library/react';

import { NeighbourNav, type Neighbours, ownsArrowKeys, useNeighbourSwipe } from '@/media/NeighbourNav';
import { preloadImage } from '@/media/prefetch';

jest.mock('@/media/prefetch', () => ({
  ...jest.requireActual<typeof import('@/media/prefetch')>('@/media/prefetch'),
  preloadImage: jest.fn(() => Promise.resolve()),
}));

const preload = jest.mocked(preloadImage);

const both: Neighbours = {
  previous: { ulid: 'NEWER', href: '/m/NEWER', type: 'photo', image_url: '/api/media/by-ulid/NEWER/asset/original' },
  next: { ulid: 'OLDER', href: '/m/OLDER', type: 'video', image_url: null },
};

function setConnection(value: unknown): void {
  Object.defineProperty(navigator, 'connection', { configurable: true, value });
}

describe('NeighbourNav', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    setConnection(undefined);
  });

  it('renders Previous and Next as labelled links to the neighbours', () => {
    render(<NeighbourNav neighbours={both} settled={false} label="Gallery" />);

    expect(screen.getByRole('navigation', { name: 'Gallery' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Previous photo' })).toHaveAttribute('href', '/m/NEWER');
    expect(screen.getByRole('link', { name: 'Next video' })).toHaveAttribute('href', '/m/OLDER');
  });

  it('hides a missing side and renders nothing without neighbours', () => {
    const { rerender, container } = render(<NeighbourNav neighbours={{ previous: null, next: both.next }} settled label="Gallery" />);
    expect(screen.queryByRole('link', { name: /Previous/ })).toBeNull();
    expect(screen.getByRole('link', { name: 'Next video' })).toBeInTheDocument();

    rerender(<NeighbourNav neighbours={null} settled label="Gallery" />);
    expect(container).toBeEmptyDOMElement();
    rerender(<NeighbourNav neighbours={{ previous: null, next: null }} settled label="Gallery" />);
    expect(container).toBeEmptyDOMElement();
  });

  it('drops links and images that are not app-relative', () => {
    render(<NeighbourNav
      neighbours={{
        previous: { ulid: 'A', href: 'javascript:alert(1)', type: 'photo', image_url: 'https://evil.example/a.jpg' },
        next: { ulid: 'B', href: '//evil.example/m/B', type: 'photo', image_url: '//evil.example/b.jpg' },
      }}
      settled
      label="Gallery"
    />);

    expect(screen.queryByRole('link')).toBeNull();
    expect(preload).not.toHaveBeenCalled();
  });

  it('follows the arrow keys unless a control owns them', () => {
    const navigate = jest.fn();
    render(<>
      <NeighbourNav neighbours={both} settled={false} label="Gallery" onNavigate={navigate} />
      <input aria-label="Title" />
      <textarea aria-label="Note" />
      <div contentEditable suppressContentEditableWarning data-testid="editable">Text</div>
      <video data-testid="video" />
      <div role="dialog"><button type="button">Inside a dialog</button></div>
    </>);

    fireEvent.keyDown(window, { key: 'ArrowLeft' });
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(navigate.mock.calls).toEqual([['/m/NEWER'], ['/m/OLDER']]);

    navigate.mockClear();
    fireEvent.keyDown(screen.getByRole('textbox', { name: 'Title' }), { key: 'ArrowLeft' });
    fireEvent.keyDown(screen.getByRole('textbox', { name: 'Note' }), { key: 'ArrowRight' });
    fireEvent.keyDown(screen.getByTestId('editable'), { key: 'ArrowLeft' });
    fireEvent.keyDown(screen.getByTestId('video'), { key: 'ArrowRight' });
    fireEvent.keyDown(screen.getByRole('button', { name: 'Inside a dialog' }), { key: 'ArrowLeft' });
    fireEvent.keyDown(window, { key: 'ArrowLeft', shiftKey: true });
    fireEvent.keyDown(window, { key: 'ArrowRight', metaKey: true });
    expect(navigate).not.toHaveBeenCalled();
  });

  it('ignores an arrow toward a missing neighbour', () => {
    const navigate = jest.fn();
    render(<NeighbourNav neighbours={{ previous: null, next: both.next }} settled label="Gallery" onNavigate={navigate} />);

    fireEvent.keyDown(window, { key: 'ArrowLeft' });
    expect(navigate).not.toHaveBeenCalled();
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(navigate).toHaveBeenCalledWith('/m/OLDER');
  });

  it('stops listening once unmounted', () => {
    const navigate = jest.fn();
    const { unmount } = render(<NeighbourNav neighbours={both} settled label="Gallery" onNavigate={navigate} />);
    unmount();
    fireEvent.keyDown(window, { key: 'ArrowRight' });
    expect(navigate).not.toHaveBeenCalled();
  });

  it('warms neighbouring photos only after the shown item settles, never videos', () => {
    const { rerender } = render(<NeighbourNav neighbours={both} settled={false} label="Gallery" />);
    expect(preload).not.toHaveBeenCalled();

    rerender(<NeighbourNav neighbours={both} settled label="Gallery" />);
    expect(preload).toHaveBeenCalledTimes(1);
    expect(preload).toHaveBeenCalledWith('/api/media/by-ulid/NEWER/asset/original', expect.objectContaining({ signal: expect.any(AbortSignal) }));
  });

  it('does not warm anything when the viewer saves data or is on 2G', () => {
    setConnection({ saveData: true });
    const { unmount } = render(<NeighbourNav neighbours={both} settled label="Gallery" />);
    unmount();
    setConnection({ effectiveType: '2g' });
    render(<NeighbourNav neighbours={both} settled label="Gallery" />);

    expect(preload).not.toHaveBeenCalled();
  });

  it('aborts warming when the page unmounts', () => {
    const { unmount } = render(<NeighbourNav neighbours={both} settled label="Gallery" />);
    const signal = preload.mock.calls[0]?.[1]?.signal;
    expect(signal?.aborted).toBe(false);

    unmount();
    expect(signal?.aborted).toBe(true);
  });
});

describe('photo swipes', () => {
  function Stage({ neighbours, navigate }: { neighbours: Neighbours; navigate: (href: string) => void }) {
    const swipe = useNeighbourSwipe(neighbours, navigate);
    return <div data-testid="photo" {...swipe}><button>Play</button></div>;
  }

  it('follows the gallery links in both directions, leaving taps, scrolling, controls and cancelled gestures alone', () => {
    const navigate = jest.fn();
    const { rerender } = render(<Stage neighbours={both} navigate={navigate} />);
    const photo = screen.getByTestId('photo');
    Object.defineProperty(photo, 'clientWidth', { value: 390 });
    const finger = { clientX: 100, clientY: 100, identifier: 1 };
    const start = (target = photo) => fireEvent.touchStart(target, { touches: [finger] });
    const end = (x: number, y = 100, target = photo) => fireEvent.touchEnd(target, { changedTouches: [{ ...finger, clientX: x, clientY: y }] });
    start(); end(48);
    start(); end(152);
    expect(navigate.mock.calls).toEqual([['/m/OLDER'], ['/m/NEWER']]);

    for (const clientX of [10, window.innerWidth - 10]) {
      fireEvent.touchStart(photo, { touches: [{ ...finger, clientX }] });
      end(120);
    }
    start(); end(91);
    start(); end(20, 220);
    start(); fireEvent.touchCancel(photo); end(0);
    start(); fireEvent.touchStart(photo, { touches: [finger, { ...finger, identifier: 2 }] }); end(0);
    const play = screen.getByRole('button');
    start(play); end(0, 100, play);
    rerender(<Stage neighbours={{ previous: null, next: { ...both.next!, href: 'https://outside.example/m' } }} navigate={navigate} />);
    start(); end(0);
    start(); end(200);
    expect(navigate).toHaveBeenCalledTimes(2);
  });
});

describe('NeighbourNav compact', () => {
  it('draws joined arrow links with the same names and keyboard shortcuts', () => {
    const navigate = jest.fn();
    render(<NeighbourNav neighbours={both} settled={false} label="Explore" variant="compact" onNavigate={navigate} />);

    expect(screen.getByRole('navigation', { name: 'Explore' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Previous photo' })).toHaveAttribute('href', '/m/NEWER');
    expect(screen.getByRole('link', { name: 'Next video' })).toHaveAttribute('href', '/m/OLDER');
    fireEvent.keyDown(window, { key: 'ArrowLeft' });
    expect(navigate).toHaveBeenCalledWith('/m/NEWER');
  });

  it('keeps a missing side as a disabled button, and names unsubmitted neighbours', () => {
    render(<NeighbourNav
      neighbours={{ previous: null, next: { ...both.next!, submitted: false } }}
      settled
      label="Gallery"
      variant="compact"
    />);

    expect(screen.getByRole('button', { name: 'No previous item' })).toBeDisabled();
    expect(screen.getByRole('link', { name: 'Next video (not submitted)' })).toBeInTheDocument();
  });
});

describe('ownsArrowKeys', () => {
  it('leaves ordinary page content to gallery navigation', () => {
    const button = document.createElement('button');
    document.body.append(button);
    expect(ownsArrowKeys(button)).toBe(false);
    expect(ownsArrowKeys(document.body)).toBe(false);
    expect(ownsArrowKeys(null)).toBe(false);
    button.remove();
  });

  it('claims sliders such as a video scrubber', () => {
    const slider = document.createElement('div');
    slider.setAttribute('role', 'slider');
    document.body.append(slider);
    expect(ownsArrowKeys(slider)).toBe(true);
    slider.remove();
  });
});
