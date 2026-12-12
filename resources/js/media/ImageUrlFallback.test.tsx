import { fireEvent, render, screen } from '@testing-library/react';

import { Avatar } from '@/components/avatar';
import { MediaThumbnail } from '@/media/MediaGrid';
import { MediaPlayer } from '@/media/MediaPlayer';
import type { MediaItem } from '@/media/types';

jest.mock('@/media/HlsVideoPlayer', () => ({ HlsVideoPlayer: () => null }));

const photo: MediaItem = {
  id: 1, ulid: '01EXAMPLE', character_id: null, type: 'photo', purpose: 'gallery',
  title: 'Example photo', mime_type: 'image/jpeg', size_bytes: 100, audience: 'everyone',
  discoverable: true, upload_status: 'ready',
  url: 'https://storage.example.test/original.jpg?signature=example',
  url_fallback: '/api/media/by-ulid/01EXAMPLE/asset/original',
  thumbnail_url: 'https://storage.example.test/thumb.jpg?signature=example',
  thumbnail_url_fallback: '/api/media/by-ulid/01EXAMPLE/asset/thumbnail',
  video: null, interests: [], character: null, created_at: null,
};
const crop = { x: 0.1, y: 0.2, width: 0.8, height: 0.5, aspect_ratio: 2 };

describe('Direct image URL fallbacks on media surfaces', () => {
  it.each([null, crop])('uses the thumbnail retry for a gallery tile with crop %p', (display_crop) => {
    render(<MediaThumbnail item={{ ...photo, display_crop }} />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    expect(image).toHaveAttribute('src', photo.thumbnail_url);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', photo.thumbnail_url_fallback);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', photo.thumbnail_url_fallback);
  });

  it('uses the original retry when a photo has no thumbnail', () => {
    render(<MediaThumbnail item={{ ...photo, thumbnail_url: null }} />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    expect(image).toHaveAttribute('src', photo.url);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', photo.url_fallback);
  });

  it.each([null, crop])('uses the original retry for the full viewer with crop %p', (display_crop) => {
    render(<MediaPlayer item={{ ...photo, display_crop }} />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    expect(image).toHaveAttribute('src', photo.url);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', photo.url_fallback);
  });

  it('preserves the supplied Library route instead of retrying the original gallery', () => {
    const saved = { ...photo, purpose: 'library' as const, ulid: '01SAVED', url_fallback: '/api/library/items/01SAVED/assets/original' };
    render(<MediaPlayer item={saved} />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', '/api/library/items/01SAVED/assets/original');
  });

  it('uses the same retry for a persona avatar', () => {
    render(<Avatar name="Example persona" src={photo.thumbnail_url} fallbackSrc={photo.thumbnail_url_fallback} />);
    const image = screen.getByRole('img', { name: 'Example persona' });
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', photo.thumbnail_url_fallback);
  });
});
