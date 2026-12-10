import { render, screen } from '@testing-library/react';

import { Avatar } from '@/components/avatar';

const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };

describe('Avatar', () => {
  it('fills the circle with the picture inside a solid border', () => {
    render(<Avatar name="Ada Lovelace" src="/avatar.jpg" crop={crop} sizeClassName="h-10 w-10" className="ring-2" />);

    const circle = screen.getByTestId('cropped-image');
    expect(circle).toHaveClass('h-10', 'w-10', 'rounded-full', 'ring-2');
    // Cover keeps the circle's own size; only contain takes the crop's shape.
    expect(circle.style.getPropertyValue('aspect-ratio')).toBe('');
    expect(circle).toContainElement(screen.getByRole('img', { name: 'Ada Lovelace' }));
  });

  it('shows the whole picture without a crop', () => {
    render(<Avatar name="Ada Lovelace" src="/avatar.jpg" crop={null} />);

    expect(screen.queryByTestId('cropped-image')).toBeNull();
    expect(screen.getByRole('img', { name: 'Ada Lovelace' })).toHaveClass('h-8', 'w-8', 'rounded-full', 'object-cover');
  });

  it('shows initials when there is no picture, crop or not', () => {
    render(<Avatar name="Ada Lovelace" src={null} crop={crop} />);

    expect(screen.queryByTestId('cropped-image')).toBeNull();
    expect(screen.queryByRole('img')).toBeNull();
    expect(screen.getByText('AL')).toBeInTheDocument();
  });
});
