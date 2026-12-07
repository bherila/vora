import { render, screen } from '@testing-library/react';

import { MediaPlayer } from '@/media/MediaPlayer';
import type { MediaItem } from '@/media/types';

jest.mock('@/media/HlsVideoPlayer', () => ({ HlsVideoPlayer: ({ src }: { src: string }) => <div data-testid="hls">{src}</div> }));
const video: MediaItem = { id: 1, ulid: 'video', character_id: null, type: 'video', purpose: 'event', title: null, mime_type: 'video/mp4', size_bytes: 5, audience: 'specific', discoverable: false, upload_status: 'ready', url: '/original.mp4', thumbnail_url: null, video: { status: 'processing', master_url: null }, interests: [], character: null, created_at: null };

it('distinguishes review from video preparation without promising a completion time', () => {
  const { rerender } = render(<MediaPlayer item={{ ...video, under_review: true }} />);
  expect(screen.getByText(/awaiting review/)).toBeInTheDocument();
  rerender(<MediaPlayer item={video} />);
  expect(screen.getByText('Video is still processing')).toBeInTheDocument();
  expect(screen.queryByText(/15–30/)).toBeNull();
  expect(screen.queryByTestId('hls')).toBeNull();
  rerender(<MediaPlayer item={{ ...video, video: { status: 'ready', master_url: '/ready.m3u8' } }} />);
  expect(screen.getByTestId('hls')).toHaveTextContent('/ready.m3u8');
  expect(screen.queryByText('/original.mp4')).toBeNull();
});

it('shows a photo without its solid border, sized like the whole image would be', () => {
  const photo: MediaItem = { ...video, type: 'photo', mime_type: 'image/jpeg', title: 'Scan', url: '/photo.jpg', video: null };
  const { rerender } = render(<MediaPlayer item={{ ...photo, display_crop: { x: 0.1, y: 0.2, width: 0.8, height: 0.5, aspect_ratio: 2 } }} className="max-h-[65vh] w-full" />);

  const box = screen.getByTestId('cropped-image');
  expect(box).toHaveClass('max-h-[65vh]', 'w-full');
  expect(box).toContainElement(screen.getByRole('img', { name: 'Scan' }));

  rerender(<MediaPlayer item={photo} className="max-h-[65vh] w-full" />);
  expect(screen.queryByTestId('cropped-image')).toBeNull();
  expect(screen.getByRole('img', { name: 'Scan' })).toHaveClass('max-h-[65vh]', 'w-full');
});
