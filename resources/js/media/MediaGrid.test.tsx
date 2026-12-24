import { act, render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';

import { MediaGrid } from '@/media/MediaGrid';
import { MediaThumbnailGrid } from '@/media/MediaThumbnailGrid';
import type { MediaItem } from '@/media/types';

jest.mock('@/components/protected-image', () => ({
  ProtectedImage: (props: ComponentProps<'img'>) => <img {...props} />,
}));

function visitorItem(): MediaItem {
  return {
    id: 7,
    ulid: '01HZX5MEDIA',
    character_id: null,
    type: 'photo',
    purpose: 'gallery',
    title: null,
    mime_type: 'image/jpeg',
    size_bytes: 100,
    audience: 'everyone',
    discoverable: true,
    upload_status: 'ready',
    url: '/api/media/by-ulid/01HZX5MEDIA/asset/original',
    thumbnail_url: null,
    video: null,
    interests: [],
    character: null,
    created_at: null,
  };
}

describe('MediaGrid visitor fallbacks', () => {
  it('adds browsing columns at large desktop breakpoints', () => {
    render(<MediaGrid items={[visitorItem()]} />);

    expect(document.querySelector('[data-layout="media-grid"]')).toHaveClass(
      'sm:grid-cols-2',
      'lg:grid-cols-4',
      'xl:grid-cols-5',
    );
  });

  it('uses fewer columns for larger profile thumbnails', () => {
    render(<MediaGrid items={[visitorItem()]} thumbnailSize="large" />);

    expect(document.querySelector('[data-layout="media-grid"]')).toHaveClass(
      'sm:grid-cols-2',
      'lg:grid-cols-3',
      '2xl:grid-cols-4',
    );
  });

  it('packs two square previews per row on phones for compact galleries', () => {
    render(<MediaGrid items={[visitorItem()]} thumbnailSize="compact" />);

    expect(document.querySelector('[data-layout="media-grid"]')).toHaveClass(
      'grid-cols-2',
      'sm:grid-cols-3',
      'lg:grid-cols-4',
    );
    expect(document.querySelector('[data-layout="media-grid"] .aspect-square')).not.toBeNull();
    expect(document.querySelector('[data-layout="media-grid"] .aspect-video')).toBeNull();
  });

  it('uses neutral copy when the visitor payload has no title or filename', () => {
    render(<MediaGrid items={[visitorItem()]} />);

    expect(screen.getByText('Untitled media')).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'Untitled media' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open Untitled media' })).toBeInTheDocument();
  });

  it('does not turn an untrusted listing URL into a link', () => {
    render(<MediaGrid items={[visitorItem()]} getHref={() => 'javascript:alert(1)'} />);

    expect(screen.queryByRole('link', { name: 'Open Untitled media' })).not.toBeInTheDocument();
  });

  it('names who shared an item when the listing includes a byline', () => {
    render(<MediaGrid items={[{ ...visitorItem(), byline: { display_name: 'Moth', avatar_url: null, href: '/characters/01HZPERSONA', is_self: false } }]} />);

    const byline = screen.getByRole('link', { name: /Moth/ });
    expect(byline).toHaveAttribute('href', '/characters/01HZPERSONA');
    expect(byline).toHaveAttribute('data-test', 'media-uploader');
  });

  it('marks the viewer\'s own media and shows no byline without one', () => {
    const { rerender } = render(<MediaGrid items={[{ ...visitorItem(), byline: { display_name: 'Ada', avatar_url: null, href: '/me', is_self: true } }]} />);
    expect(screen.getByRole('link', { name: /Ada \(you\)/ })).toHaveAttribute('href', '/me');

    rerender(<MediaGrid items={[visitorItem()]} />);
    expect(document.querySelector('[data-test="media-uploader"]')).toBeNull();
  });
});

describe('loading priority', () => {
  it('loads the first row of each layout at once with high priority and the rest lazily', () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    // The first tile has a border crop, so the hints reach a cropped image too.
    const items = Array.from({ length: 6 }, (_, index) => ({ ...visitorItem(), id: index + 1, title: `Photo ${index + 1}`, display_crop: index === 0 ? crop : null }));
    render(<MediaGrid items={items} />);

    const images = items.map((item) => screen.getByRole('img', { name: item.title }));
    images.slice(0, 5).forEach((image) => {
      expect(image).toHaveAttribute('loading', 'eager');
      expect(image).toHaveAttribute('fetchpriority', 'high');
      expect(image).toHaveAttribute('decoding', 'async');
    });
    expect(images[5]).toHaveAttribute('loading', 'lazy');
    expect(images[5]).not.toHaveAttribute('fetchpriority');
  });

  it('uses the row width of the larger profile thumbnails', () => {
    const items = Array.from({ length: 5 }, (_, index) => ({ ...visitorItem(), id: index + 1, title: `Photo ${index + 1}` }));
    render(<MediaGrid items={items} thumbnailSize="large" />);

    expect(screen.getByRole('img', { name: 'Photo 4' })).toHaveAttribute('loading', 'eager');
    expect(screen.getByRole('img', { name: 'Photo 5' })).toHaveAttribute('loading', 'lazy');
  });
});

describe('photo borders', () => {
  it('fills a tile with the picture inside a solid border', () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    const { rerender } = render(<MediaGrid items={[{ ...visitorItem(), title: 'Scan', thumbnail_url: '/thumb.jpg', display_crop: crop }]} />);

    const tile = screen.getByTestId('cropped-image');
    expect(tile).toHaveClass('h-full', 'w-full');
    expect(tile).toContainElement(screen.getByRole('img', { name: 'Scan' }));

    rerender(<MediaGrid items={[{ ...visitorItem(), title: 'Scan', thumbnail_url: '/thumb.jpg', display_crop: null }]} />);
    expect(screen.queryByTestId('cropped-image')).toBeNull();
    expect(screen.getByRole('img', { name: 'Scan' })).toBeInTheDocument();
  });
});

describe('MediaGrid tile type badges', () => {
  const live = { status: 'ready' as const, master_url: '/live.m3u8', duration_ms: 2000 };

  it('says in the link when a tile has no picture yet', () => {
    render(<MediaGrid items={[{ ...visitorItem(), title: 'Clip', type: 'video', upload_status: 'processing' }]} />);
    expect(screen.getByRole('link', { name: 'Open Clip, Processing…' })).toBeInTheDocument();
  });

  it('marks a video with a camera and its length, and a Live Photo with LIVE', () => {
    render(<MediaGrid items={[
      { ...visitorItem(), id: 1, title: 'Clip', type: 'video', video_duration_ms: 75_400 },
      { ...visitorItem(), id: 2, title: 'Moment', live },
      { ...visitorItem(), id: 3, title: 'Still' },
    ]} />);

    const clip = screen.getByRole('link', { name: 'Open Clip, No preview' });
    expect(clip.querySelector('[data-test="tile-video-badge"]')).toHaveTextContent('Video');
    expect(clip.querySelector('[data-test="tile-video-duration"]')).toHaveTextContent('1:15');
    expect(screen.getByRole('link', { name: 'Open Moment' })).toHaveTextContent('Live Photo');
    const still = screen.getByRole('link', { name: 'Open Still' });
    expect(still).not.toHaveTextContent(/Video|LIVE|Live Photo/);
  });

  it('leaves out the length until it is known', () => {
    render(<MediaGrid items={[{ ...visitorItem(), title: 'Clip', type: 'video', video_duration_ms: null }]} />);

    const clip = screen.getByRole('link', { name: 'Open Clip, No preview' });
    expect(clip.querySelector('[data-test="tile-video-badge"]')).not.toBeNull();
    expect(clip.querySelector('[data-test="tile-video-duration"]')).toBeNull();
  });

  it('moves the camera past the selection checkbox', () => {
    render(<MediaGrid items={[{ ...visitorItem(), title: 'Clip', type: 'video' }]} onSelectionChange={() => {}} />);

    expect(document.querySelector('[data-test="tile-video-badge"]')).toHaveClass('left-11');
  });
});

describe('MediaGrid photo versions', () => {
  const byline = (display_name: string, is_self = false) => ({ display_name, avatar_url: null, href: `/users/${display_name}`, is_self });

  it('marks a card that stands for several versions with their count', () => {
    render(<MediaGrid items={[
      { ...visitorItem(), id: 1, title: 'Grouped', versions: { count: 3 } },
      { ...visitorItem(), id: 2, title: 'Single' },
      { ...visitorItem(), id: 3, title: 'Alone', versions: { count: 1 } },
    ]} />);

    const grouped = screen.getByRole('link', { name: 'Open Grouped' });
    expect(grouped.querySelector('[data-test="tile-versions-badge"]')).toHaveTextContent('3 versions');
    expect(screen.getByRole('link', { name: 'Open Single' }).querySelector('[data-test="tile-versions-badge"]')).toBeNull();
    expect(screen.getByRole('link', { name: 'Open Alone' }).querySelector('[data-test="tile-versions-badge"]')).toBeNull();
    expect(document.querySelector('[data-test="media-version-uploaders"]')).toBeNull();
  });

  it('names who shared the versions when bylines are on', () => {
    render(<MediaGrid items={[{ ...visitorItem(), title: 'Grouped', byline: byline('Moth'), versions: { count: 2, uploaders: [byline('Moth'), byline('Ada', true)] } }]} />);

    expect(document.querySelector('[data-test="media-version-uploaders"]')).toHaveTextContent('Versions shared by Moth, Ada (you)');
  });
});

it('windows thumbnails and avatars across cards and short day sections without resetting controls', () => {
  const original = window.IntersectionObserver;
  const unobserve = jest.fn();
  const disconnect = jest.fn();
  let notify: (entries: Partial<IntersectionObserverEntry>[]) => void;
  window.IntersectionObserver = jest.fn((callback) => {
    notify = callback;
    return { observe: jest.fn(), unobserve, disconnect };
  }) as unknown as typeof IntersectionObserver;
  try {
    const items = Array.from({ length: 70 }, (_, index) => ({
      ...visitorItem(), id: index + 1, title: `Photo ${index + 1}`, thumbnail_url: `/thumb/${index + 1}`,
      byline: { display_name: 'Guest', avatar_url: '/avatar.jpg', is_self: false, href: '/guest' },
    }));
    const { container, unmount } = render(<>
      <MediaGrid items={items} renderActions={() => <input aria-label="Keep" type="checkbox" />} />
      <MediaThumbnailGrid items={[items[0]!]} gallerySize={items.length} priorityCount={0} getHref={() => '/events'} />
    </>);
    expect(window.IntersectionObserver).toHaveBeenCalledTimes(1);
    const card = container.querySelectorAll('[data-slot="card"]')[20]!;
    const day = container.querySelector('[data-layout="media-thumbnails"] a > span')!;
    const control = card.querySelector('input')!;
    control.click();
    const intersect = (isIntersecting: boolean): void => {
      act(() => notify([{ target: card, isIntersecting }, { target: day, isIntersecting }]));
    };
    expect(card.querySelectorAll('img')).toHaveLength(0);
    intersect(true);
    expect(card.querySelectorAll('img')).toHaveLength(2);
    expect(day.querySelector('img')).toHaveAttribute('src', '/thumb/1');
    intersect(false);
    expect(card.querySelectorAll('img')).toHaveLength(0);
    expect(day.querySelector('img')).toBeNull();
    intersect(true);
    expect(card.querySelector('input')).toBeChecked();
    unmount();
    expect(unobserve).toHaveBeenCalledWith(day);
    expect(disconnect).toHaveBeenCalledTimes(1);
  } finally {
    window.IntersectionObserver = original;
  }
});
