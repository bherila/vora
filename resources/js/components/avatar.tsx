import { ProtectedImage } from '@/components/protected-image';
import { cn } from '@/lib/utils';
import { type BorderCrop, CroppedImage } from '@/media/CroppedImage';

interface AvatarProps {
  /** Display name — used for the alt text and the initials fallback. */
  name: string;
  /** Signed avatar URL, or null/undefined when the user has no profile picture. */
  src?: string | null | undefined;
  fallbackSrc?: string | null | undefined;
  /** The picture inside the profile picture's solid border, when it is shown without it. */
  crop?: BorderCrop | null | undefined;
  /** Tailwind size classes for the circle (height + width). Defaults to h-8 w-8. */
  sizeClassName?: string;
  className?: string;
}

/** Up to two initials derived from a display name, e.g. "Ada Lovelace" -> "AL". */
function initialsFor(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean);
  const first = parts[0] ?? '';
  if (first === '') return '?';
  if (parts.length === 1) return first.slice(0, 2).toUpperCase();
  const last = parts[parts.length - 1] ?? '';
  return ((first[0] ?? '') + (last[0] ?? '')).toUpperCase() || '?';
}

/**
 * A user/character avatar: shows the profile picture when present, otherwise a
 * deterministic initials circle so every named user reads as a person. Image
 * loads through ProtectedImage (no drag/context-menu) to match the rest of the
 * media surfaces. A picture with a solid border is shown without it.
 */
export function Avatar({ name, src, fallbackSrc, crop, sizeClassName = 'h-8 w-8', className }: AvatarProps) {
  if (src && crop) {
    return (
      <CroppedImage
        src={src} fallbackSrc={fallbackSrc}
        alt={name}
        crop={crop}
        fit="cover"
        className={cn(sizeClassName, 'inline-block shrink-0 rounded-full', className)}
      />
    );
  }

  if (src) {
    return (
      <ProtectedImage
        src={src}
        fallbackSrc={fallbackSrc}
        alt={name}
        className={cn(sizeClassName, 'shrink-0 rounded-full object-cover', className)}
      />
    );
  }

  return (
    <span
      aria-hidden="true"
      className={cn(
        sizeClassName,
        'inline-flex shrink-0 items-center justify-center rounded-full bg-muted text-xs font-medium text-muted-foreground',
        className,
      )}
    >
      {initialsFor(name)}
    </span>
  );
}
