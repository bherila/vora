import { act, render, screen } from '@testing-library/react';

import { type BorderCrop, coverImageRect, CROP_EDGE_INSET, cropLayout, CroppedImage, insetCrop } from './CroppedImage';

// A 1920×1080 frame with 138 px bars above and below: 1920×804 inside.
const letterbox: BorderCrop = { x: 0, y: 0.127778, width: 1, height: 0.744444, aspect_ratio: 2.38806 };
// A 1000×800 scan on a mat: 800×400 inside, at (100, 160).
const mat: BorderCrop = { x: 0.1, y: 0.2, width: 0.8, height: 0.5, aspect_ratio: 2 };

/** The crop's edges in percent of the box, given where the whole image goes. */
const cropEdges = (crop: BorderCrop, image: { left: number; top: number; width: number; height: number }) => ({
  left: image.left + crop.x * image.width,
  right: image.left + (crop.x + crop.width) * image.width,
  top: image.top + crop.y * image.height,
  bottom: image.top + (crop.y + crop.height) * image.height,
});

describe('coverImageRect', () => {
  it('fills a box of the crop\'s shape with exactly the crop', () => {
    for (const crop of [letterbox, mat]) {
      const edges = cropEdges(crop, coverImageRect(crop, crop.aspect_ratio));
      expect(edges.left).toBeCloseTo(0);
      expect(edges.right).toBeCloseTo(100);
      expect(edges.top).toBeCloseTo(0);
      expect(edges.bottom).toBeCloseTo(100);
    }
  });

  it('covers a square tile with the crop\'s middle, never the border', () => {
    const image = coverImageRect(mat, 1);
    const edges = cropEdges(mat, image);
    // Full height of the crop; its wider sides are trimmed evenly.
    expect(edges.top).toBeCloseTo(0);
    expect(edges.bottom).toBeCloseTo(100);
    expect(edges.left).toBeCloseTo(-50);
    expect(edges.right).toBeCloseTo(150);
    // The image keeps its own shape: 1000×800 is 1.25 wide per unit high.
    expect(image.width / image.height).toBeCloseTo(1.25);
  });

  it('covers a tall box with the crop\'s full width', () => {
    const edges = cropEdges(letterbox, coverImageRect(letterbox, 3));
    expect(edges.left).toBeCloseTo(0);
    expect(edges.right).toBeCloseTo(100);
    expect(edges.top).toBeLessThan(0.001);
    expect(edges.bottom).toBeGreaterThan(99.999);
  });
});

describe('insetCrop', () => {
  it('trims each bordered side and keeps the image\'s own edges', () => {
    const inset = insetCrop(letterbox);
    expect(inset.x).toBe(0);
    expect(inset.width).toBe(1);
    expect(inset.y).toBeCloseTo(letterbox.y + CROP_EDGE_INSET);
    expect(inset.height).toBeCloseTo(letterbox.height - 2 * CROP_EDGE_INSET);
    // Same pixels per unit: a shorter crop is a wider shape.
    expect(inset.aspect_ratio).toBeCloseTo(letterbox.aspect_ratio * letterbox.height / inset.height);

    const matInset = insetCrop(mat);
    expect(matInset.x).toBeCloseTo(0.105);
    expect(matInset.width).toBeCloseTo(0.79);
    expect(matInset.y).toBeCloseTo(0.205);
    expect(matInset.height).toBeCloseTo(0.49);
  });

  it('leaves a sliver of a picture as it is', () => {
    const sliver = { x: 0.5, y: 0, width: 0.01, height: 1, aspect_ratio: 0.01 };
    expect(insetCrop(sliver)).toEqual(sliver);
  });
});

describe('cropLayout', () => {
  it('letterboxes the crop in a wider box, keeping its shape', () => {
    const { clip, image } = cropLayout(mat, 4, 'contain');
    expect(clip.height).toBeCloseTo(100);
    expect(clip.width).toBeCloseTo(50);
    expect(clip.left).toBeCloseTo(25);
    expect(clip.top).toBeCloseTo(0);
    // Inside the window, exactly the crop.
    const edges = cropEdges(mat, image);
    expect([edges.left, edges.right, edges.top, edges.bottom].map((v) => Math.round(v * 1000) / 1000)).toEqual([0, 100, 0, 100]);
  });

  it('pillarboxes the crop in a taller box', () => {
    const { clip } = cropLayout(mat, 1, 'contain');
    expect(clip.width).toBeCloseTo(100);
    expect(clip.height).toBeCloseTo(50);
    expect(clip.top).toBeCloseTo(25);
  });

  it('fills the whole box when covering', () => {
    expect(cropLayout(mat, 1, 'cover')).toEqual({ clip: { left: 0, top: 0, width: 100, height: 100 }, image: coverImageRect(mat, 1) });
  });
});

describe('CroppedImage', () => {
  const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };

  it('renders the image inside a clipping box', () => {
    render(<CroppedImage src="https://storage.test/1.jpg" alt="Sunset" crop={crop} className="w-40" loading="lazy" />);

    const box = screen.getByTestId('cropped-image');
    expect(box).toHaveClass('relative', 'overflow-hidden', 'w-40');
    const image = screen.getByRole('img', { name: 'Sunset' });
    expect(box).toContainElement(image);
    expect(image).toHaveAttribute('src', 'https://storage.test/1.jpg');
    expect(image).toHaveAttribute('loading', 'lazy');
    expect(image).toHaveClass('absolute', 'max-w-none');
  });

  it('sets the geometry through the CSSOM, which the style-src policy allows', () => {
    const setProperty = jest.spyOn(CSSStyleDeclaration.prototype, 'setProperty');
    const { rerender } = render(<CroppedImage src="https://storage.test/1.jpg" alt="Sunset" crop={crop} />);

    const shown = insetCrop(crop);
    const expected = coverImageRect(shown, shown.aspect_ratio);
    expect(setProperty.mock.calls).toEqual(expect.arrayContaining([['aspect-ratio', String(shown.aspect_ratio)], ['height', `${expected.height}%`], ['top', `${expected.top}%`]]));
    const image = screen.getByRole('img', { name: 'Sunset' });
    expect(parseFloat(image.style.getPropertyValue('height'))).toBeCloseTo(expected.height);
    expect(parseFloat(image.style.getPropertyValue('top'))).toBeCloseTo(expected.top);

    // A new crop moves the image.
    const next = { ...crop, y: 0.2, height: 0.5, aspect_ratio: 3.2 };
    rerender(<CroppedImage src="https://storage.test/1.jpg" alt="Sunset" crop={next} />);
    const moved = coverImageRect(insetCrop(next), insetCrop(next).aspect_ratio);
    expect(parseFloat(image.style.getPropertyValue('height'))).toBeCloseTo(moved.height);
    expect(parseFloat(image.style.getPropertyValue('top'))).toBeCloseTo(moved.top);
    expect(parseFloat(screen.getByTestId('cropped-image').style.getPropertyValue('aspect-ratio'))).toBeCloseTo(insetCrop(next).aspect_ratio);
    setProperty.mockRestore();
  });

  it('lays out for the size the page gives the box, and follows resizes', () => {
    let size = { width: 400, height: 400 };
    const rect = jest.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ ...size, x: 0, y: 0, top: 0, left: 0, right: size.width, bottom: size.height, toJSON: () => ({}) }));
    let resized: (() => void) | undefined;
    const original = globalThis.ResizeObserver;
    globalThis.ResizeObserver = class {
      constructor(callback: () => void) { resized = callback; }
      observe(): void {}
      unobserve(): void {}
      disconnect(): void {}
    } as unknown as typeof ResizeObserver;
    try {
      render(<CroppedImage src="https://storage.test/1.jpg" alt="Tile" crop={mat} fit="cover" className="h-full w-full" />);
      const box = screen.getByTestId('cropped-image');
      const image = screen.getByRole('img', { name: 'Tile' });
      // A tile has its own size: no aspect ratio is forced on it.
      expect(box.style.getPropertyValue('aspect-ratio')).toBe('');
      expect(parseFloat(image.style.getPropertyValue('height'))).toBeCloseTo(coverImageRect(insetCrop(mat), 1).height);

      size = { width: 800, height: 200 };
      act(() => resized?.());
      expect(parseFloat(image.style.getPropertyValue('width'))).toBeCloseTo(coverImageRect(insetCrop(mat), 4).width);
    } finally {
      globalThis.ResizeObserver = original;
      rect.mockRestore();
    }
  });
});
