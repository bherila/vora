import { render, screen } from '@testing-library/react';

import { MediaGrid } from '@/media/MediaGrid';
import type { MediaItem } from '@/media/types';

jest.mock('@/components/protected-image', () => ({
  ProtectedImage: ({ alt }: { alt: string }) => <img alt={alt} />,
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
