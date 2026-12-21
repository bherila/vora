import { normalizeMediaFile, uploadMimeType } from './fileTypes';
import { mediaTypeForFile } from './types';

test.each([
  ['x.avif', '', 'image/avif', 'photo'],
  ['x.webp', 'application/octet-stream', 'image/webp', 'photo'],
  ['x.JPG', '', 'image/jpeg', 'photo'],
  ['x.gif', '', 'image/gif', 'photo'],
  ['clip.MOV', '', 'video/quicktime', 'video'],
  ['camera.HEIC', '', 'image/heic', 'photo'],
] as const)('an untyped %s is uploaded as %s', (name, type, mime, kind) => {
  const original = new File(['bytes'], name, { type, lastModified: 123 });
  const normalized = normalizeMediaFile(original);
  expect(uploadMimeType(original)).toBe(mime);
  expect(normalized.type).toBe(mime);
  expect([normalized.name, normalized.size, normalized.lastModified]).toEqual([name, original.size, 123]);
  expect(mediaTypeForFile(original)).toBe(kind);
  expect(mediaTypeForFile(normalized)).toBe(kind);
});

test('a declared type is left alone, so JPEG bytes under a .HEIC name stay JPEG', () => {
  const webp = new File(['webp'], 'x.webp', { type: 'image/webp' });
  expect(normalizeMediaFile(webp)).toBe(webp);
  const jpeg = new File(['jpeg'], 'photo.HEIC', { type: 'image/jpeg' });
  expect(normalizeMediaFile(jpeg)).toBe(jpeg);
  expect(mediaTypeForFile(jpeg)).toBe('photo');
});

test('an untyped file with an unknown or missing extension stays unsupported', () => {
  for (const name of ['notes.txt', 'avif', 'archive.zip']) {
    const file = new File(['x'], name);
    expect(normalizeMediaFile(file)).toBe(file);
    expect(mediaTypeForFile(file)).toBeNull();
  }
});
