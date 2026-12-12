import { fireEvent, render, screen } from '@testing-library/react';

import { type SharedItem, SharedMediaPage } from '@/share/view';

jest.mock('@/media/HlsVideoPlayer', () => ({
  HlsVideoPlayer: ({ src }: { src: string }) => <div data-testid="hls" data-src={src} />,
}));

function item(overrides: Partial<SharedItem> = {}): SharedItem {
  return {
    title: 'Sunset walk',
    byline: 'Night Owl',
    type: 'photo',
    image_url: '/s/token/image/display',
    poster_url: null,
    hls_url: null,
    expires_at: '2026-12-14T00:00:00Z',
    ...overrides,
  };
}

describe('SharedMediaPage', () => {
  it('shows a photo with its title and byline', () => {
    render(<SharedMediaPage share={item()} />);

    expect(screen.getByRole('heading', { name: 'Sunset walk' })).toBeInTheDocument();
    expect(screen.getByText('Shared from Night Owl')).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'Sunset walk' })).toHaveAttribute('src', `${window.location.origin}/s/token/image/display`);
    expect(screen.getByText(/This link works until/)).toBeInTheDocument();
  });

  it('shows a photo without its solid border', () => {
    render(<SharedMediaPage share={item({ display_crop: { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 } })} />);

    const box = screen.getByTestId('cropped-image');
    expect(box).toContainElement(screen.getByRole('img', { name: 'Sunset walk' }));
    expect(screen.getByRole('img', { name: 'Sunset walk' })).toHaveAttribute('src', `${window.location.origin}/s/token/image/display`);
  });

  it('keeps the still and plays an opted-in clip through its share link', () => {
    render(<SharedMediaPage share={item({ live: { status: 'ready', duration_ms: 2200, master_url: '/s/token/hls/master.m3u8' } })} />);
    expect(screen.getByRole('img')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /LIVE/ }));
    expect(screen.getByTestId('hls')).toHaveAttribute('data-src', `${window.location.origin}/s/token/hls/master.m3u8`);
  });

  it('plays a video through the link', () => {
    render(<SharedMediaPage share={item({ type: 'video', image_url: null, hls_url: '/s/token/hls/master.m3u8' })} />);

    expect(screen.getByTestId('hls')).toHaveAttribute('data-src', '/s/token/hls/master.m3u8');
    expect(screen.queryByRole('img')).toBeNull();
  });

  it('refuses an image from another origin', () => {
    render(<SharedMediaPage share={item({ title: null, image_url: 'https://elsewhere.example/x.jpg' })} />);

    expect(screen.getByRole('heading', { name: 'Shared media' })).toBeInTheDocument();
    expect(screen.queryByRole('img')).toBeNull();
    expect(screen.getByText('This item cannot be shown.')).toBeInTheDocument();
  });
});
