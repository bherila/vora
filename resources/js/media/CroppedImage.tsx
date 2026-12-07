import type { CSSProperties } from 'react';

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
 * Inline styles that show only `crop` of an image filling a box with the
 * crop's aspect ratio: the image is scaled up and moved so the crop fills the
 * box, and the box hides the rest. The image file is never changed.
 */
export function croppedImageStyles(crop: BorderCrop): { box: CSSProperties; image: CSSProperties } {
  return {
    box: { aspectRatio: String(crop.aspect_ratio) },
    image: {
      position: 'absolute',
      maxWidth: 'none',
      width: `${100 / crop.width}%`,
      height: `${100 / crop.height}%`,
      left: `${(-crop.x / crop.width) * 100}%`,
      top: `${(-crop.y / crop.height) * 100}%`,
    },
  };
}

interface CroppedImageProps {
  src: string;
  alt: string;
  crop: BorderCrop;
  className?: string;
}

/** An image shown without its solid border (see BorderCrop). */
export function CroppedImage({ src, alt, crop, className }: CroppedImageProps) {
  const styles = croppedImageStyles(crop);
  return (
    <div className={cn('relative overflow-hidden', className)} style={styles.box} data-testid="cropped-image">
      <ProtectedImage src={src} alt={alt} style={styles.image} />
    </div>
  );
}
