import { fireEvent, render, screen } from '@testing-library/react';
import type { ComponentProps } from 'react';

import { MediaThumbnailGrid, THUMBNAIL_GRID_FIRST_ROW } from '@/media/MediaThumbnailGrid';
import type { MediaItem } from '@/media/types';

jest.mock('@/components/protected-image', () => ({
  ProtectedImage: (props: ComponentProps<'img'>) => <img {...props} />,
}));

function item(id: number, title: string, changes: Partial<MediaItem> = {}): MediaItem {
  return {
    id, ulid: `media-${id}`, character_id: null, type: 'photo', purpose: 'gallery', title,
    mime_type: 'image/jpeg', size_bytes: 100, audience: 'everyone', discoverable: true,
    upload_status: 'ready', url: `/photo-${id}`, thumbnail_url: `/thumb-${id}`, video: null,
    interests: [], character: null, created_at: null, ...changes,
  };
}

const items = [item(1, 'Toast'), item(2, 'First dance'), item(3, 'Still uploading', { upload_status: 'pending' })];

describe('MediaThumbnailGrid', () => {
  it('renders caption-free square tiles that open each item', () => {
    render(<MediaThumbnailGrid items={items} getHref={(media) => `/events?item=${media.ulid}`} />);

    expect(screen.getByRole('link', { name: 'Open Toast' })).toHaveAttribute('href', '/events?item=media-1');
    expect(screen.getByRole('img', { name: 'First dance' }).closest('li')).toHaveClass('aspect-square');
    expect(screen.queryByText('Toast')).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
  });

  it('toggles selection instead of opening while selecting, skipping unselectable items', () => {
    const onSelectionChange = jest.fn();
    const { rerender } = render(<MediaThumbnailGrid items={items} getHref={(media) => `/m/${media.ulid}`} selecting selectedIds={[]} onSelectionChange={onSelectionChange} canSelect={(media) => media.upload_status === 'ready'} />);

    expect(screen.queryByRole('link')).toBeNull();
    expect(screen.queryByRole('checkbox', { name: 'Select Still uploading' })).toBeNull();
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select First dance' }));
    expect(onSelectionChange).toHaveBeenCalledWith([2]);

    rerender(<MediaThumbnailGrid items={items} getHref={(media) => `/m/${media.ulid}`} selecting selectedIds={[2]} onSelectionChange={onSelectionChange} canSelect={(media) => media.upload_status === 'ready'} />);
    expect(screen.getByRole('checkbox', { name: 'Select First dance' })).toBeChecked();
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select First dance' }));
    expect(onSelectionChange).toHaveBeenLastCalledWith([]);
  });

  it('loads the first row at once with high priority and the rest lazily', () => {
    const many = Array.from({ length: THUMBNAIL_GRID_FIRST_ROW + 2 }, (_, index) => item(index + 1, `Photo ${index + 1}`));
    render(<MediaThumbnailGrid items={many} getHref={(media) => `/m/${media.ulid}`} />);

    const images = screen.getAllByRole('img');
    images.slice(0, THUMBNAIL_GRID_FIRST_ROW).forEach((image) => {
      expect(image).toHaveAttribute('loading', 'eager');
      expect(image).toHaveAttribute('fetchpriority', 'high');
      expect(image).toHaveAttribute('decoding', 'async');
    });
    images.slice(THUMBNAIL_GRID_FIRST_ROW).forEach((image) => {
      expect(image).toHaveAttribute('loading', 'lazy');
      expect(image).not.toHaveAttribute('fetchpriority');
      expect(image).toHaveAttribute('decoding', 'async');
    });
  });

  it('lets a later section of a gallery load lazily from its first tile', () => {
    render(<MediaThumbnailGrid items={items} getHref={(media) => `/m/${media.ulid}`} priorityCount={0} />);

    screen.getAllByRole('img').forEach((image) => expect(image).toHaveAttribute('loading', 'lazy'));
  });
});
