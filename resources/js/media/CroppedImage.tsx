import { useLayoutEffect, useRef } from 'react';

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

/** CSS property (kebab-case) to value. */
export type CssProperties = Record<string, string>;

/**
 * The geometry that shows only `crop` of an image filling a box with the
 * crop's aspect ratio: the image is scaled up and moved so the crop fills the
 * box, and the box (`overflow-hidden`) hides the rest. The image file is never
 * changed.
 */
export function croppedImageStyles(crop: BorderCrop): { box: CssProperties; image: CssProperties } {
  return {
    box: { 'aspect-ratio': String(crop.aspect_ratio) },
    image: {
      width: `${100 / crop.width}%`,
      height: `${100 / crop.height}%`,
      left: `${(-crop.x / crop.width) * 100}%`,
      top: `${(-crop.y / crop.height) * 100}%`,
    },
  };
}

/**
 * Sets properties through the CSSOM. The CSP (`style-src 'self'`) blocks
 * `style` attributes in markup but not script-set CSSOM properties, so this
 * keeps per-photo geometry, which no class can hold, within the policy.
 */
function applyStyles(element: HTMLElement | null, properties: CssProperties): void {
  if (!element) return;
  for (const [name, value] of Object.entries(properties)) {
    element.style.setProperty(name, value);
  }
}

interface CroppedImageProps {
  src: string;
  alt: string;
  crop: BorderCrop;
  className?: string;
}

/** An image shown without its solid border (see BorderCrop). */
export function CroppedImage({ src, alt, crop, className }: CroppedImageProps) {
  const box = useRef<HTMLDivElement>(null);
  const image = useRef<HTMLImageElement>(null);
  const { x, y, width, height, aspect_ratio } = crop;

  useLayoutEffect(() => {
    const styles = croppedImageStyles({ x, y, width, height, aspect_ratio });
    applyStyles(box.current, styles.box);
    applyStyles(image.current, styles.image);
  }, [x, y, width, height, aspect_ratio]);

  return (
    <div ref={box} className={cn('relative overflow-hidden', className)} data-testid="cropped-image">
      <ProtectedImage ref={image} src={src} alt={alt} className="absolute max-w-none" />
    </div>
  );
}
