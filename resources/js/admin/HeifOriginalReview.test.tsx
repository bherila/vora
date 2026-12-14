import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import { prepareHeifPreview } from '@/media/heifPhoto';
import { type AdminMediaItem } from '@/media/types';

import { originalUrl } from './HeifOriginalReview';
import { AdminMediaPage } from './media';

jest.mock('@/media/heifPhoto', () => ({ ...jest.requireActual<typeof import('@/media/heifPhoto')>('@/media/heifPhoto'), prepareHeifPreview: jest.fn() }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), postResponse: jest.fn() } }));
jest.mock('@/media/HlsVideoPlayer', () => ({ HlsVideoPlayer: ({ src, controls, autoPlayMuted }: { src: string; controls?: boolean; autoPlayMuted?: boolean }) => <div data-testid="clip" data-src={src} data-audible={controls && !autoPlayMuted} /> }));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() }, Toaster: () => null }));

const item: AdminMediaItem = {
  id: 41, ulid: 'photo-one', type: 'photo', purpose: 'event', title: 'HEIC photo',
  mime_type: 'image/heic', original_filename: 'camera.HEIC', size_bytes: 15,
  upload_status: 'ready', audience: 'everyone', discoverable: false,
  url: 'https://storage.test/uploader-preview.jpg', thumbnail_url: 'https://storage.test/uploader-preview.jpg', video: null,
  created_at: '2026-10-23T00:00:00Z', character_id: null, character: null, interests: [],
  moderation_status: 'pending', moderation_notes: null, moderated_at: null, moderated_by_user_id: null,
  file_hash: null, duplicate_of_media_id: null, download_url: 'https://storage.test/stored-original.heic', review_version: 'v1',
  user: { id: 1, name: 'Uploader', email: 'uploader@example.test' },
};
const fetchOriginal = jest.fn();

beforeEach(() => {
  jest.clearAllMocks();
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [item], meta: { has_more: false } });
  jest.mocked(fetchWrapper.postResponse).mockResolvedValue({ ok: true, status: 200, data: { success: true } });
  jest.mocked(prepareHeifPreview).mockResolvedValue(new Blob(['verified-preview'], { type: 'image/jpeg' }));
  fetchOriginal.mockResolvedValue({ ok: true, headers: { get: () => '15' }, body: null, blob: async () => new Blob(['actual-original']) });
  Object.defineProperty(globalThis, 'fetch', { configurable: true, value: fetchOriginal });
  Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: jest.fn(() => `blob:${window.location.origin}/verified-photo`) });
  Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: jest.fn() });
});

test('approval requires independently fetching, decoding and displaying the stored original', async () => {
  const view = render(<AdminMediaPage />);
  const approve = await screen.findByRole('button', { name: 'Approve' });
  expect(approve).toBeDisabled();
  expect(screen.getByText(/Uploader preview — check the original/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Check original' }));
  const decoded = await screen.findByRole('img', { name: 'Verified preview decoded from the stored original' });
  expect(fetchOriginal).toHaveBeenCalledWith(item.download_url, expect.objectContaining({ credentials: 'omit', signal: expect.any(AbortSignal) }));
  const original = jest.mocked(prepareHeifPreview).mock.calls[0]?.[0];
  expect(original).toBeInstanceOf(File);
  expect([original?.type, original?.name, original?.size]).toEqual(['image/heic', 'camera.HEIC', 15]);
  expect(approve).toBeDisabled();
  fireEvent.load(decoded);
  await waitFor(() => expect(approve).toBeEnabled());
  fireEvent.click(approve);
  await waitFor(() => expect(fetchWrapper.postResponse).toHaveBeenCalledWith('/api/admin/media/41/moderate', { action: 'approve', notes: null, review_version: 'v1' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled());
  expect(await screen.findByRole('button', { name: 'Check original' })).toBeEnabled();
  view.unmount();
  expect(URL.revokeObjectURL).toHaveBeenCalledWith(`blob:${window.location.origin}/verified-photo`);
});

test('an oversized or unavailable original remains unapprovable while rejection stays available', async () => {
  fetchOriginal.mockResolvedValue({ ok: true, headers: { get: () => '1000' } });
  render(<AdminMediaPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Check original' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('exceeds the photo review size limit');
  expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled();
  expect(screen.getByRole('button', { name: 'Reject' })).toBeEnabled();
  expect(prepareHeifPreview).not.toHaveBeenCalled();
});

test('leaving the review queue aborts an in-flight original fetch', async () => {
  fetchOriginal.mockImplementation((_url, options: RequestInit) => new Promise((_resolve, reject) => options.signal?.addEventListener('abort', () => reject(options.signal?.reason))));
  const view = render(<AdminMediaPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Check original' }));
  await waitFor(() => expect(fetchOriginal).toHaveBeenCalledTimes(1));
  const signal = fetchOriginal.mock.calls[0]?.[1].signal as AbortSignal;
  view.unmount();
  expect(signal.aborted).toBe(true);
});

test.each(['image/heic', 'image/jpeg'])('reviewers can listen to %s Live Photo clips', async (mime_type) => {
  const live = { status: 'ready' as const, master_url: '/api/media/41/live/master.m3u8', duration_ms: 2000 };
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [{ ...item, mime_type, live }], meta: { has_more: false } });
  render(<AdminMediaPage />);
  fireEvent.click(await screen.findByText('Review Live Photo with sound'));
  expect(await screen.findByTestId('clip')).toHaveAttribute('data-audible', 'true');
  expect(screen.getByTestId('clip')).toHaveAttribute('data-src', live.master_url);
});

test('a HEIC Live Photo keeps its original check and lets the reviewer play its clip', async () => {
  const live = { status: 'ready' as const, master_url: '/api/media/41/live/master.m3u8', duration_ms: 2000 };
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [{ ...item, live }], meta: { has_more: false } });
  render(<AdminMediaPage />);
  const check = await screen.findByRole('button', { name: 'Check original' });
  // A press on the still's own controls is not a press-and-hold of the photo.
  fireEvent.pointerDown(check, { pointerType: 'touch' });
  expect(screen.getByRole('button', { name: /^LIVE/ })).toHaveAttribute('aria-pressed', 'false');
  fireEvent.pointerUp(check, { pointerType: 'touch' });

  fireEvent.click(screen.getByRole('button', { name: /^LIVE/ }));
  expect(screen.getByRole('button', { name: /^LIVE/ })).toHaveAttribute('aria-pressed', 'true');
  fireEvent.click(check);
  fireEvent.load(await screen.findByRole('img', { name: 'Verified preview decoded from the stored original' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Approve' })).toBeEnabled());
});

test('only a loopback page may fetch an original from HTTP loopback storage', () => {
  const stored = 'http://127.0.0.1:19000/vora-staging-photos/uploads/original.heif';
  expect(originalUrl(stored, { hostname: '127.0.0.1' })).toBe(stored);
  expect(originalUrl(stored, { hostname: 'localhost' })).toBe(stored);
  expect(originalUrl(stored, { hostname: 'vora.example.test' })).toBeNull();
  expect(originalUrl('http://storage.example.test/original.heif', { hostname: '127.0.0.1' })).toBeNull();
  expect(originalUrl('https://storage.test/stored-original.heic', { hostname: 'vora.example.test' })).toBe('https://storage.test/stored-original.heic');
  expect(originalUrl(null, { hostname: '127.0.0.1' })).toBeNull();
});
