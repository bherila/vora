import { render, screen } from '@testing-library/react';

import { CroppedImage, croppedImageStyles } from './CroppedImage';

describe('croppedImageStyles', () => {
  it('scales and moves the image so the crop fills a box of its aspect ratio', () => {
    // A 1920×1080 frame with 138 px bars above and below: 1920×804 inside.
    const styles = croppedImageStyles({ x: 0, y: 0.127778, width: 1, height: 0.744444, aspect_ratio: 2.38806 });

    expect(styles.box['aspect-ratio']).toBe('2.38806');
    expect(parseFloat(styles.image.width!)).toBeCloseTo(100);
    expect(parseFloat(styles.image.height!)).toBeCloseTo(134.33, 1);
    expect(parseFloat(styles.image.left!)).toBeCloseTo(0);
    expect(parseFloat(styles.image.top!)).toBeCloseTo(-17.16, 1);
  });

  it('crops a mat on every side', () => {
    const styles = croppedImageStyles({ x: 0.1, y: 0.2, width: 0.8, height: 0.5, aspect_ratio: 1.5 });

    expect(parseFloat(styles.image.width!)).toBeCloseTo(125);
    expect(parseFloat(styles.image.height!)).toBeCloseTo(200);
    expect(parseFloat(styles.image.left!)).toBeCloseTo(-12.5);
    expect(parseFloat(styles.image.top!)).toBeCloseTo(-40);
  });
});

describe('CroppedImage', () => {
  const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };

  it('renders the image inside a clipping box', () => {
    render(<CroppedImage src="https://storage.test/1.jpg" alt="Sunset" crop={crop} className="w-40" />);

    const box = screen.getByTestId('cropped-image');
    expect(box).toHaveClass('relative', 'overflow-hidden', 'w-40');
    const image = screen.getByRole('img', { name: 'Sunset' });
    expect(box).toContainElement(image);
    expect(image).toHaveAttribute('src', 'https://storage.test/1.jpg');
    expect(image).toHaveClass('absolute', 'max-w-none');
  });

  it('sets the geometry through the CSSOM, which the style-src policy allows', () => {
    const setProperty = jest.spyOn(CSSStyleDeclaration.prototype, 'setProperty');
    const { rerender } = render(<CroppedImage src="https://storage.test/1.jpg" alt="Sunset" crop={crop} />);

    expect(setProperty.mock.calls).toEqual(expect.arrayContaining([
      ['aspect-ratio', '2'], ['width', '100%'], ['height', '125%'], ['left', '0%'], ['top', '-12.5%'],
    ]));
    const image = screen.getByRole('img', { name: 'Sunset' });
    expect(image.style.getPropertyValue('height')).toBe('125%');
    expect(image.style.getPropertyValue('top')).toBe('-12.5%');

    // A new crop moves the image.
    rerender(<CroppedImage src="https://storage.test/1.jpg" alt="Sunset" crop={{ ...crop, y: 0.2, height: 0.5 }} />);
    expect(image.style.getPropertyValue('height')).toBe('200%');
    expect(image.style.getPropertyValue('top')).toBe('-40%');
    setProperty.mockRestore();
  });
});
