import { ProtectedImage } from '@/components/protected-image';
import type { EventMediaItem } from '@/events/types';
import type { PhotoVersion } from '@/events/usePhotoVersions';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { CroppedImage } from '@/media/CroppedImage';

export function photoFormat(item: EventMediaItem): string {
  if (item.mime_type === 'image/jpeg') return 'JPEG';
  return item.mime_type.replace(/^image\//, '').toUpperCase();
}

/** "Preferred" or "Version 2", as the picker and the Ungroup panel label versions. */
export function versionName(version: PhotoVersion | null, preferredUlid: string): string {
  if (!version) return t('This version');
  return version.variant.ulid === preferredUlid ? t('Preferred') : t('Version :number', { number: version.number });
}

/** Whether the loaded versions come from more than one uploader, so labels name them. */
export function severalUploaders(entries: PhotoVersion[]): boolean {
  return new Set(entries.map(({ variant }) => variant.uploader.id)).size > 1;
}

interface VersionThumbProps {
  variant: EventMediaItem;
  /** Sizes the image; the picture fills it. */
  className: string;
  /** cover trims to the box (strip); contain shows the whole picture (comparing). */
  fit: 'contain' | 'cover';
}

/** A version's thumbnail without its solid border, or its format when it has none. */
export function VersionThumb({ variant, className, fit }: VersionThumbProps) {
  if (!variant.thumbnail_url) return <span className={cn('grid place-items-center text-xs font-medium', className)}>{photoFormat(variant)}</span>;
  return variant.display_crop
    ? <CroppedImage src={variant.thumbnail_url} fallbackSrc={variant.thumbnail_url_fallback} alt="" crop={variant.display_crop} fit={fit} loading="lazy" className={className} />
    : <ProtectedImage src={variant.thumbnail_url} fallbackSrc={variant.thumbnail_url_fallback} alt="" loading="lazy" className={cn(className, fit === 'cover' ? 'object-cover' : 'object-contain')} />;
}
