import { heifMimeType } from '@/media/heifPhoto';

/**
 * The upload formats in config/media.php, by file extension. Some pickers,
 * drops and directory entries give a file no MIME type (notably HEIC, AVIF,
 * WebP and QuickTime originals), so its extension names the type instead.
 */
export const UPLOAD_TYPES_BY_EXTENSION: ReadonlyMap<string, string> = new Map(Object.entries({
  jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp',
  gif: 'image/gif', avif: 'image/avif', heic: 'image/heic', heif: 'image/heif',
  mp4: 'video/mp4', mov: 'video/quicktime', webm: 'video/webm', mkv: 'video/x-matroska',
}));

/**
 * The type a file is uploaded as: the browser's own, or, when it gave none,
 * the one its extension names. A declared type always wins, so JPEG bytes an
 * iPhone exported under a .HEIC name stay JPEG (heifMimeType()).
 */
export function uploadMimeType(file: File): string {
  const heif = heifMimeType(file);
  if (heif !== null) return heif;
  if (file.type !== '' && file.type !== 'application/octet-stream') return file.type;
  const extension = file.name.includes('.') ? file.name.split('.').pop()?.toLowerCase() ?? '' : '';
  return UPLOAD_TYPES_BY_EXTENSION.get(extension) ?? file.type;
}

/** The file with its upload type declared, so the content type the server signs matches. */
export function normalizeMediaFile(file: File): File {
  const type = uploadMimeType(file);
  return type === file.type ? file : new File([file], file.name, { type, lastModified: file.lastModified });
}
