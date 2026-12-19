import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { PhotoDetails, PhotoVersionsChooser } from '@/events/PhotoVersionsChooser';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn() } }));

const item: EventMediaItem = {
  id: 1, ulid: 'heic-original', character_id: null, type: 'photo', purpose: 'event', title: 'A moment',
  mime_type: 'image/heic', size_bytes: 1024, audience: 'specific', discoverable: false,
  upload_status: 'ready', url: '/display', thumbnail_url: '/thumb', video: null, interests: [], character: null,
  created_at: null, event: { ulid: 'event', name: 'Welcome' }, uploader: { id: 3, display_name: 'Alex' },
  owned: false, download_url: '/download-original', favorited: false,
  photo_versions: { visible_count: 2, preferred_ulid: 'jpeg-original', is_preferred: false },
  photo_details: { width: 2048, height: 1536, metadata_known: false, has_gps: false, has_capture_time: false, has_camera: false },
};
const preferred: EventMediaItem = {
  ...item, id: 2, ulid: 'jpeg-original', mime_type: 'image/jpeg', uploader: { id: 7, display_name: 'Sam' },
  photo_versions: { visible_count: 2, preferred_ulid: 'jpeg-original', is_preferred: true },
  photo_details: { width: 4000, height: 3000, metadata_known: true, has_gps: true, has_capture_time: true, has_camera: true },
};
const meta = { current_page: 1, last_page: 1, per_page: 24, total: 2, has_more: false };
const response = { data: [preferred, item], meta, preferred_ulid: preferred.ulid };

describe('Event photo versions', () => {
  beforeEach(() => { jest.resetAllMocks(); jest.mocked(fetchWrapper.get).mockResolvedValue(response); });

  it('shows the strip automatically, selects in one tap and keeps metadata behind Details', async () => {
    const choose = jest.fn();
    render(<PhotoVersionsChooser item={item} onChoose={choose} />);
    const preferredButton = await screen.findByRole('button', { name: 'View version 1 · JPEG · Sam' });
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media/heic-original/variants?page=1');
    const current = screen.getByRole('button', { name: 'View version 2 · HEIC · Alex' });
    expect(current).toBeDisabled();
    expect(current).toHaveAttribute('aria-current', 'true');
    expect(preferredButton).toBeEnabled();
    expect(screen.queryByText(/4000 × 3000 pixels/)).toBeNull();
    fireEvent.click(preferredButton);
    expect(choose).toHaveBeenCalledWith('jpeg-original');
    const toggle = screen.getByRole('button', { name: 'Details' });
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    fireEvent.click(toggle);
    expect(screen.getByText('Preferred version')).toBeInTheDocument();
    expect(screen.getByText(/4000 × 3000 pixels/)).toBeInTheDocument();
    expect(screen.getByText('Capture time · Camera details · Location metadata')).toBeInTheDocument();
    expect(screen.getByText('Metadata not inspected')).toBeInTheDocument();
    fireEvent.click(toggle);
    expect(screen.queryByText(/4000 × 3000 pixels/)).toBeNull();
    expect(preferredButton).toBeVisible();
    expect(fetchWrapper.get).toHaveBeenCalledTimes(1);
  });

  it('offers a remove mode only for versions the viewer may change', async () => {
    const remove = jest.fn();
    render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} canRemove={(version) => version.ulid === 'jpeg-original'} onRemove={remove} />);
    const toggle = await screen.findByRole('button', { name: 'Remove…' });
    expect(screen.queryByRole('button', { name: /from the group/ })).toBeNull();
    fireEvent.click(toggle);
    expect(screen.getByRole('button', { name: 'Done' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.queryByRole('button', { name: 'Remove version 2 from the group · Alex' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Remove version 1 from the group · Sam' }));
    expect(remove).toHaveBeenCalledWith(preferred);
    expect(screen.getByText(/Choose a version to take out of this group/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
    expect(screen.queryByRole('button', { name: /from the group/ })).toBeNull();
  });

  it('shows no remove mode when the viewer may change no version', async () => {
    render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} canRemove={() => false} onRemove={jest.fn()} />);
    await screen.findByRole('button', { name: 'View version 1 · JPEG · Sam' });
    expect(screen.queryByRole('button', { name: 'Remove…' })).toBeNull();
  });

  it('reloads the versions after a removal', async () => {
    const { rerender } = render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} revision={0} />);
    await screen.findByRole('button', { name: 'View version 1 · JPEG · Sam' });
    rerender(<PhotoVersionsChooser item={item} onChoose={jest.fn()} revision={1} />);
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledTimes(2));
  });

  it('paginates without retaining earlier result pages and provides previous navigation', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce({ ...response, meta: { ...meta, last_page: 2, has_more: true, total: 25 } })
      .mockResolvedValueOnce({ data: [{ ...preferred, ulid: 'last-original' }], preferred_ulid: preferred.ulid, meta: { ...meta, current_page: 2, last_page: 2, total: 25 } });
    render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} />);
    fireEvent.click(await screen.findByRole('button', { name: 'More versions' }));
    expect(await screen.findByRole('button', { name: 'View version 25 · JPEG · Sam' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'View version 1 · JPEG · Sam' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Viewing · HEIC · Alex' })).toHaveAttribute('aria-current', 'true');
    expect(screen.getByRole('button', { name: 'More versions' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Previous versions' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/events/media/heic-original/variants?page=1'));
  });

  it('returns to the last available page when versions are removed during pagination', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce({ ...response, meta: { ...meta, last_page: 2, has_more: true, total: 25 } })
      .mockResolvedValueOnce({ data: [], preferred_ulid: preferred.ulid, meta: { ...meta, current_page: 2 } });
    render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} />);
    fireEvent.click(await screen.findByRole('button', { name: 'More versions' }));
    expect(await screen.findByRole('button', { name: 'View version 1 · JPEG · Sam' })).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenNthCalledWith(2, '/api/events/media/heic-original/variants?page=2');
    expect(fetchWrapper.get).toHaveBeenNthCalledWith(3, '/api/events/media/heic-original/variants?page=1');
    expect(screen.queryByText('No other versions are available.')).toBeNull();
    expect(screen.queryByLabelText('Version pages')).toBeNull();
    expect(fetchWrapper.get).toHaveBeenCalledTimes(3);
  });

  it('keeps errors recoverable without exposing stale version actions', async () => {
    jest.mocked(fetchWrapper.get).mockRejectedValueOnce('These versions are no longer available.');
    render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} />);
    expect(await screen.findByRole('alert')).toHaveTextContent('These versions are no longer available.');
    expect(screen.queryByRole('list')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Try versions again' }));
    expect(await screen.findByRole('button', { name: 'View version 1 · JPEG · Sam' })).toBeInTheDocument();
  });

  it('ignores a late response after moving to an independent photo', async () => {
    let resolve!: (value: typeof response) => void;
    jest.mocked(fetchWrapper.get).mockReturnValue(new Promise((done) => { resolve = done; }));
    const { rerender } = render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} />);
    expect(screen.getByRole('status')).toHaveTextContent('Loading versions');
    rerender(<PhotoVersionsChooser item={{ ...item, photo_versions: null }} onChoose={jest.fn()} />);
    await act(async () => { resolve(response); });
    expect(screen.queryByRole('list')).toBeNull();
  });

  it('removes the strip if only one version remains accessible', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, meta: { ...meta, total: 1 }, data: [item] });
    render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} />);
    await waitFor(() => expect(screen.queryByRole('status')).toBeNull());
    expect(screen.queryByLabelText('Photo versions')).toBeNull();
  });

  it('does not offer grouping for independent or pending photos', () => {
    render(<PhotoVersionsChooser item={{ ...item, photo_versions: null, under_review: true }} onChoose={jest.fn()} />);
    expect(screen.queryByLabelText('Photo versions')).toBeNull();
    expect(fetchWrapper.get).not.toHaveBeenCalled();
  });

  it('disables version selection while the concrete item is changing', async () => {
    const { rerender } = render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} />);
    await screen.findByRole('button', { name: 'View version 1 · JPEG · Sam' });
    rerender(<PhotoVersionsChooser item={item} onChoose={jest.fn()} disabled />);
    expect(screen.getByRole('button', { name: 'View version 1 · JPEG · Sam' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Details' })).toBeDisabled();
  });

  it('shows a bordered version without its border, and others whole', async () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: [{ ...preferred, display_crop: crop }, { ...item, display_crop: null }] });
    render(<PhotoVersionsChooser item={item} onChoose={jest.fn()} />);

    const cropped = within(await screen.findByRole('button', { name: 'View version 1 · JPEG · Sam' })).getByTestId('cropped-image');
    expect(cropped).toHaveClass('h-16', 'w-16');
    expect(cropped.querySelector('img')).toHaveAttribute('src', '/thumb');
    const whole = screen.getByRole('button', { name: 'View version 2 · HEIC · Alex' });
    expect(within(whole).queryByTestId('cropped-image')).toBeNull();
    expect(whole.querySelector('img')).toHaveAttribute('src', '/thumb');
  });

  it('describes known metadata absence without rendering raw EXIF fields', () => {
    render(<PhotoDetails item={{ ...item, photo_details: { width: null, height: null, metadata_known: true, has_gps: false, has_capture_time: false, has_camera: false } }} />);
    expect(screen.getByText('No capture, camera or location metadata detected')).toBeInTheDocument();
    expect(screen.getByText('HEIC · 1.0 KB')).toBeInTheDocument();
  });
});
