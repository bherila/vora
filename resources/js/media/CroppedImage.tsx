import { type ComponentProps, useLayoutEffect, useRef, useState } from 'react';

import { ProtectedImage } from '@/components/protected-image';
import { cn } from '@/lib/utils';

/**
 * The picture inside a photo's solid border, as the server reports it: the
 * crop in fractions of the upright image, and the cropped picture's width /
 * height. A thumbnail is the whole image scaled, so the same fractions apply
 * to it.
 */
export interface BorderCrop {
  x: number;
  y: number;
  width: number;
  height: number;
  aspect_ratio: number;
}

/**
 * How the cropped picture fills its box, as `object-fit` would:
 * - contain: the whole crop, letterboxed when the box has another shape. With
 *   no size of its own, the box takes the crop's aspect ratio.
 * - cover: the box is filled, trimming the crop's longer side (grid tiles).
 */
export type CropFit = 'contain' | 'cover';

/**
 * How far inside each bordered edge the picture is shown, as a share of the
 * image. The worker's crop may keep a pixel or two of border, and scaling
 * blends the next pixel into the edge; this trims both.
 */
export const CROP_EDGE_INSET = 0.005;

/**
 * The crop trimmed by CROP_EDGE_INSET on each side that has a border (an edge
 * of the image itself is kept), with its aspect ratio to match.
 */
export function insetCrop(crop: BorderCrop): BorderCrop {
  const trim = (start: number, size: number): [number, number] => {
    const before = start > 0 ? CROP_EDGE_INSET : 0;
    const after = start + size < 1 ? CROP_EDGE_INSET : 0;
    // A sliver of a picture keeps what it has.
    return size - before - after > size / 2 ? [start + before, size - before - after] : [start, size];
  };
  const [x, width] = trim(crop.x, crop.width);
  const [y, height] = trim(crop.y, crop.height);
  return { x, y, width, height, aspect_ratio: (crop.aspect_ratio * (width / crop.width)) / (height / crop.height) };
}

/** A rectangle in percent of its parent. */
export interface PercentRect {
  left: number;
  top: number;
  width: number;
  height: number;
}

/**
 * Where the whole image goes, in percent of a box of `boxAspect` (width /
 * height), so the crop covers the box and is centred in it. When the box has
 * the crop's own aspect ratio, the crop fills it exactly.
 */
export function coverImageRect(crop: BorderCrop, boxAspect: number): PercentRect {
  // The whole image's width / height, from the crop's.
  const imageAspect = (crop.aspect_ratio * crop.height) / crop.width;
  let width: number;
  let height: number;
  if (crop.aspect_ratio >= boxAspect) {
    height = 100 / crop.height;
    width = (height * imageAspect) / boxAspect;
  } else {
    width = 100 / crop.width;
    height = (width * boxAspect) / imageAspect;
  }
  return {
    left: 50 - (crop.x + crop.width / 2) * width,
    top: 50 - (crop.y + crop.height / 2) * height,
    width,
    height,
  };
}

/**
 * The layout of a cropped image in a box of `boxAspect`: `clip` is the
 * visible window (the crop's shape, centred, for contain; the whole box for
 * cover) and `image` places the whole image inside that window.
 */
export function cropLayout(crop: BorderCrop, boxAspect: number, fit: CropFit): { clip: PercentRect; image: PercentRect } {
  if (fit === 'cover') {
    return { clip: { left: 0, top: 0, width: 100, height: 100 }, image: coverImageRect(crop, boxAspect) };
  }
  const clip = crop.aspect_ratio >= boxAspect
    ? { left: 0, width: 100, height: (boxAspect / crop.aspect_ratio) * 100, top: 0 }
    : { top: 0, height: 100, width: (crop.aspect_ratio / boxAspect) * 100, left: 0 };
  clip.left = (100 - clip.width) / 2;
  clip.top = (100 - clip.height) / 2;
  return { clip, image: coverImageRect(crop, crop.aspect_ratio) };
}

/**
 * Sets a rectangle through the CSSOM. The CSP (`style-src 'self'`) blocks
 * `style` attributes in markup but not script-set CSSOM properties, so this
 * keeps per-photo geometry, which no class can hold, within the policy.
 */
function placeRect(element: HTMLElement | null, rect: PercentRect): void {
  if (!element) return;
  element.style.setProperty('left', `${rect.left}%`);
  element.style.setProperty('top', `${rect.top}%`);
  element.style.setProperty('width', `${rect.width}%`);
  element.style.setProperty('height', `${rect.height}%`);
}

/** The element's width / height once laid out, or null before. */
function measuredAspect(element: HTMLElement | null): number | null {
  if (!element) return null;
  const { width, height } = element.getBoundingClientRect();
  return width > 0 && height > 0 ? width / height : null;
}

/** How and when the image loads, passed to the `<img>` as is. */
export type ImageLoadProps = Pick<ComponentProps<'img'>, 'loading' | 'decoding' | 'fetchPriority' | 'onLoad' | 'onError'>;

interface CroppedImageProps extends ImageLoadProps {
  src: string;
  fallbackSrc?: string | null | undefined;
  alt: string;
  crop: BorderCrop;
  fit?: CropFit;
  /** Sizes the box, as the uncropped image's classes would. */
  className?: string | undefined;
}

/**
 * An image shown without its solid border (see BorderCrop). The image file is
 * never changed: the box clips it to the crop. The box is measured, so the
 * crop keeps its shape whatever size the page gives the box.
 */
export function CroppedImage({ src, alt, crop, fit = 'contain', className, ...imageProps }: CroppedImageProps) {
  const box = useRef<HTMLDivElement>(null);
  const clip = useRef<HTMLDivElement>(null);
  const image = useRef<HTMLImageElement>(null);
  const [boxAspect, setBoxAspect] = useState<number | null>(null);
  const { x, y, width, height, aspect_ratio } = crop;

  useLayoutEffect(() => {
    const element = box.current;
    const measure = (): void => setBoxAspect(measuredAspect(element));
    measure();
    if (!element || typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(measure);
    observer.observe(element);
    return () => observer.disconnect();
  }, []);

  useLayoutEffect(() => {
    const current = insetCrop({ x, y, width, height, aspect_ratio });
    // A box with no size of its own takes the crop's shape.
    if (fit === 'contain') box.current?.style.setProperty('aspect-ratio', String(current.aspect_ratio));
    else box.current?.style.removeProperty('aspect-ratio');
    const layout = cropLayout(current, boxAspect ?? current.aspect_ratio, fit);
    placeRect(clip.current, layout.clip);
    placeRect(image.current, layout.image);
  }, [x, y, width, height, aspect_ratio, fit, boxAspect]);

  return (
    <div ref={box} className={cn('relative overflow-hidden', className)} data-testid="cropped-image">
      <div ref={clip} className="absolute overflow-hidden">
        <ProtectedImage ref={image} src={src} alt={alt} {...imageProps} className="absolute max-w-none" />
      </div>
    </div>
  );
}
