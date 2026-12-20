import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { PhotoDetails, stripSlots, useEventPhotoVersions } from '@/events/PhotoVersionsChooser';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn() } }));
jest.mock('sonner', () => ({ toast: { success: jest.fn() } }));

const item: EventMediaItem = {
  id: 1, ulid: 'heic-original', character_id: null, type: 'photo', purpose: 'event', title: 'A moment',
  mime_type: 'image/heic', size_bytes: 1024, audience: 'specific', discoverable: false,
  upload_status: 'ready', url: '/display', thumbnail_url: '/thumb', video: null, interests: [], character: null,
  created_at: null, event: { ulid: 'event', name: 'Welcome' }, uploader: { id: 3, display_name: 'Alex' },
  owned: true, download_url: '/download-original', favorited: false,
  photo_versions: { visible_count: 2, preferred_ulid: 'jpeg-original', is_preferred: false },
  photo_details: { width: 2048, height: 1536, metadata_known: false, has_gps: false, has_capture_time: false, has_camera: false },
};
const preferred: EventMediaItem = {
  ...item, id: 2, ulid: 'jpeg-original', mime_type: 'image/jpeg', uploader: { id: 7, display_name: 'Sam' }, owned: false,
  photo_versions: { visible_count: 2, preferred_ulid: 'jpeg-original', is_preferred: true },
};
const meta = { current_page: 1, last_page: 1, per_page: 24, total: 2, has_more: false };
const response = { data: [preferred, item], meta, preferred_ulid: preferred.ulid };

/** The preferred version (Sam's), then Alex's copies numbered from 2. */
function group(size: number): EventMediaItem[] {
  return [preferred, ...Array.from({ length: size - 1 }, (_, index) => ({ ...item, id: 10 + index, ulid: `copy-${index + 2}`, title: `Copy ${index + 2}` }))];
}

interface HarnessProps {
  shown?: EventMediaItem;
  wide?: boolean;
  disabled?: boolean;
  onChoose?: (ulid: string) => void;
  canSeparate?: (version: EventMediaItem) => boolean;
  onSeparated?: (ulids: string[]) => void;
}

/** The viewer's places for versions: the strip, the version line, the panel and the stage. */
function Harness({ shown = item, wide = true, disabled = false, onChoose = jest.fn(), canSeparate, onSeparated }: HarnessProps) {
  const versions = useEventPhotoVersions({ item: shown, enabled: true, wide, disabled, onChoose, canSeparate, onSeparated });
  return <div>
    <div data-testid="strip">{versions.strip}</div>
    <div data-testid="line">{versions.versionLine}</div>
    {versions.panel}
    <p data-testid="stage">{versions.stageItem.ulid}</p>
    {versions.ungrouping && <button type="button" onClick={versions.cancelUngroup}>Press Esc</button>}
  </div>;
}

describe('Event photo versions', () => {
  beforeEach(() => { jest.resetAllMocks(); jest.mocked(fetchWrapper.get).mockResolvedValue(response); });

  it('shows a small strip that selects in one tap, with no remove mode, details expander or "of" text', async () => {
    const choose = jest.fn();
    render(<Harness onChoose={choose} />);
    const strip = await screen.findByRole('region', { name: 'Photo versions' });
    const preferredButton = await within(strip).findByRole('button', { name: 'Show the preferred version · JPEG · Sam' });
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media/heic-original/variants?page=1');
    const current = within(strip).getByRole('button', { name: 'Show version 2 · HEIC · Alex' });
    expect(current).toBeDisabled();
    expect(current).toHaveAttribute('aria-current', 'true');
    fireEvent.click(preferredButton);
    expect(choose).toHaveBeenCalledWith('jpeg-original');
    expect(within(strip).queryByRole('button', { name: /^Choose from all/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Remove|Details/ })).toBeNull();
    expect(screen.queryByText(/of 2/)).toBeNull();
    expect(screen.getByTestId('line')).toHaveTextContent('2 versions · Version 2');
    expect(fetchWrapper.get).toHaveBeenCalledTimes(1);
  });

  it('keeps a fixed number of slots: four wide and five narrow, then one less and +N', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: group(6), meta: { ...meta, total: 6 } });
    const shown = { ...item, ulid: 'copy-2' };
    const { unmount } = render(<Harness shown={shown} wide />);
    let strip = await screen.findByRole('region', { name: 'Photo versions' });
    expect(await within(strip).findByRole('button', { name: 'Choose from all 6 versions' })).toHaveTextContent('+3');
    expect(within(strip).getAllByRole('button')).toHaveLength(4);
    unmount();
    render(<Harness shown={shown} wide={false} />);
    strip = await screen.findByRole('region', { name: 'Photo versions' });
    expect(await within(strip).findByRole('button', { name: 'Choose from all 6 versions' })).toHaveTextContent('+2');
    expect(within(strip).getAllByRole('button')).toHaveLength(5);
  });

  it('puts the version on screen in the last slot when it is not among the first, so its ring stays', () => {
    const versions = group(6).map((variant, index) => ({ variant, number: index + 1 }));
    const { shown, more } = stripSlots(versions, 6, versions[5]!.variant, 4);
    expect(shown.map(({ number }) => number)).toEqual([1, 2, 6]);
    expect(more).toBe(3);
    // A deep link to a version past the first page.
    const later = { ...item, ulid: 'on-page-two' };
    expect(stripSlots(versions, 30, later, 5).shown.map(({ variant }) => variant.ulid)).toEqual(['jpeg-original', 'copy-2', 'copy-3', 'on-page-two']);
    expect(stripSlots(versions.slice(0, 2), 2, versions[1]!.variant, 4)).toEqual({ shown: versions.slice(0, 2), more: 0 });
  });

  it('shows a version from a later page in the strip and reaches every page in the picker', async () => {
    const later = { ...item, ulid: 'on-page-two', uploader: { id: 9, display_name: 'Kim' } };
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce({ ...response, data: group(6), meta: { ...meta, total: 7, last_page: 2, has_more: true, per_page: 6 } })
      .mockResolvedValueOnce({ ...response, data: [later], meta: { ...meta, total: 7, current_page: 2, last_page: 2, has_more: false, per_page: 6 } });
    const choose = jest.fn();
    render(<Harness shown={later} onChoose={choose} />);
    const strip = await screen.findByRole('region', { name: 'Photo versions' });
    expect(await within(strip).findByRole('button', { name: 'Show this version · HEIC · Kim' })).toHaveAttribute('aria-current', 'true');
    fireEvent.click(within(strip).getByRole('button', { name: 'Choose from all 7 versions' }));
    const picker = await screen.findByRole('dialog', { name: '7 versions' });
    expect(within(picker).getAllByRole('button', { name: /^(Preferred|Version \d)/ })).toHaveLength(6);
    // Several uploaders: each version names its uploader.
    expect(within(picker).getByRole('button', { name: 'Preferred · Sam' })).toBeInTheDocument();
    fireEvent.click(within(picker).getByRole('button', { name: 'More versions' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/events/media/on-page-two/variants?page=2'));
    expect(await within(picker).findByRole('button', { name: 'Version 7 · Kim' })).toHaveAttribute('aria-current', 'true');
    expect(within(picker).queryByRole('button', { name: 'More versions' })).toBeNull();
    fireEvent.click(within(picker).getByRole('button', { name: 'Version 3 · Alex' }));
    expect(choose).toHaveBeenCalledWith('copy-3');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('steps through the picker with the arrow keys, and names no uploader when there is one', async () => {
    const versions = group(6).map((variant) => ({ ...variant, uploader: item.uploader }));
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: versions, meta: { ...meta, total: 6 } });
    render(<Harness shown={versions[1]!} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Choose from all 6 versions' }));
    const picker = await screen.findByRole('dialog', { name: '6 versions' });
    const second = within(picker).getByRole('button', { name: 'Version 2' });
    expect(second).toHaveAttribute('aria-current', 'true');
    await waitFor(() => expect(second).toHaveFocus());
    fireEvent.keyDown(second, { key: 'ArrowRight' });
    expect(within(picker).getByRole('button', { name: 'Version 3' })).toHaveFocus();
    fireEvent.keyDown(document.activeElement!, { key: 'ArrowLeft' });
    fireEvent.keyDown(document.activeElement!, { key: 'ArrowLeft' });
    expect(within(picker).getByRole('button', { name: 'Preferred' })).toHaveFocus();
    // Without permission to take any version out, the picker offers no Ungroup.
    expect(within(picker).queryByRole('button', { name: 'Ungroup…' })).toBeNull();
    fireEvent.click(within(picker).getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('offers Ungroup only when the viewer may take a version out', async () => {
    const { unmount } = render(<Harness canSeparate={() => false} onSeparated={jest.fn()} />);
    await screen.findByRole('region', { name: 'Photo versions' });
    expect(screen.queryByRole('button', { name: 'Ungroup…' })).toBeNull();
    unmount();
    // The preferred version always stays, so being able to take out only it is not enough.
    render(<Harness canSeparate={(version) => version.ulid === preferred.ulid} onSeparated={jest.fn()} />);
    await screen.findByRole('region', { name: 'Photo versions' });
    expect(screen.queryByRole('button', { name: 'Ungroup…' })).toBeNull();
  });

  it('marks versions in the Ungroup panel and takes them out in one preview and confirmation', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: group(4), meta: { ...meta, total: 4 } });
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ data: { count: 2, uploaders: 1, confirmation: 'review' } }).mockResolvedValueOnce({ data: { count: 2, uploaders: 1 } });
    const separated = jest.fn();
    render(<Harness shown={{ ...item, ulid: 'copy-2' }} canSeparate={(version) => version.owned} onSeparated={separated} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Ungroup…' }));

    const panel = screen.getByRole('region', { name: 'Ungroup' });
    // While ungrouping the strip steps aside.
    expect(screen.queryByRole('region', { name: 'Photo versions' })).toBeNull();
    expect(within(panel).getByText(/The preferred version stays/)).toBeInTheDocument();
    expect(within(panel).getByRole('button', { name: 'Preferred · Sam: Stays' })).not.toHaveAttribute('aria-pressed');
    expect(within(panel).getByRole('button', { name: 'Ungroup' })).toBeDisabled();

    fireEvent.click(within(panel).getByRole('button', { name: 'Version 3 · Alex: Stays' }));
    expect(screen.getByTestId('stage')).toHaveTextContent('copy-3');
    expect(within(panel).getByRole('button', { name: 'Version 3 · Alex: Taking out' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(within(panel).getByRole('button', { name: 'Version 4 · Alex: Stays' }));
    expect(within(panel).getByText('2 marked. They become their own photos; nothing is deleted.')).toBeInTheDocument();
    // Tapping a version that stays shows it, without marking it.
    fireEvent.click(within(panel).getByRole('button', { name: 'Preferred · Sam: Stays' }));
    expect(screen.getByTestId('stage')).toHaveTextContent('jpeg-original');

    fireEvent.click(within(panel).getByRole('button', { name: 'Ungroup 2 versions' }));
    await waitFor(() => expect(separated).toHaveBeenCalledWith(['copy-3', 'copy-4']));
    expect(fetchWrapper.post).toHaveBeenNthCalledWith(1, '/api/events/media/organize', { action: 'separate', event: 'event', files: ['copy-3', 'copy-4'] });
    expect(fetchWrapper.post).toHaveBeenNthCalledWith(2, '/api/events/media/organize', { action: 'separate', event: 'event', files: ['copy-3', 'copy-4'], confirmation: 'review' });
    expect(toast.success).toHaveBeenCalledWith('Ungrouped 2 versions. They are their own photos now.');
    expect(screen.queryByRole('region', { name: 'Ungroup' })).toBeNull();
    expect(screen.getByTestId('stage')).toHaveTextContent('copy-2');
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledTimes(2));
  });

  it('locks another uploader’s version for a non-admin and cancels without changing anything', async () => {
    const theirs = { ...item, id: 30, ulid: 'theirs', owned: false, uploader: { id: 7, display_name: 'Sam' } };
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: [preferred, item, theirs], meta: { ...meta, total: 3 } });
    render(<Harness canSeparate={(version) => version.owned} onSeparated={jest.fn()} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Ungroup…' }));
    const panel = screen.getByRole('region', { name: 'Ungroup' });
    expect(within(panel).getByText(/🔒 is another uploader’s version/)).toBeInTheDocument();
    fireEvent.click(within(panel).getByRole('button', { name: 'Version 3 · Sam: Admins only' }));
    expect(within(panel).getByRole('button', { name: 'Version 3 · Sam: Admins only' })).not.toHaveAttribute('aria-pressed');
    expect(screen.getByTestId('stage')).toHaveTextContent('theirs');
    fireEvent.click(within(panel).getByRole('button', { name: 'Version 2 · Alex: Stays' }));
    fireEvent.click(within(panel).getByRole('button', { name: 'Cancel' }));
    expect(screen.queryByRole('region', { name: 'Ungroup' })).toBeNull();
    expect(screen.getByTestId('stage')).toHaveTextContent('heic-original');
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Ungroup…' }));
    fireEvent.click(screen.getByRole('button', { name: 'Press Esc' }));
    expect(screen.queryByRole('region', { name: 'Ungroup' })).toBeNull();
  });

  it('keeps the panel open with the error when the preview is refused', async () => {
    jest.mocked(fetchWrapper.post).mockRejectedValueOnce('No matching photos or the selection changed.');
    const separated = jest.fn();
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: group(3), meta: { ...meta, total: 3 } });
    render(<Harness canSeparate={() => true} onSeparated={separated} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Ungroup…' }));
    fireEvent.click(screen.getByRole('button', { name: 'Version 2 · Alex: Stays' }));
    fireEvent.click(screen.getByRole('button', { name: 'Version 3 · Alex: Stays' }));
    fireEvent.click(screen.getByRole('button', { name: 'Ungroup 2 versions' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('No matching photos or the selection changed.');
    expect(screen.getByRole('region', { name: 'Ungroup' })).toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
    expect(separated).not.toHaveBeenCalled();
  });

  it('offers Ungroup… in the picker, which closes it and opens the panel', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: group(6), meta: { ...meta, total: 6 } });
    render(<Harness canSeparate={() => true} onSeparated={jest.fn()} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Choose from all 6 versions' }));
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Ungroup…' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(screen.getByRole('region', { name: 'Ungroup' })).toBeInTheDocument();
  });

  it('keeps errors recoverable without exposing stale version actions', async () => {
    jest.mocked(fetchWrapper.get).mockRejectedValueOnce('These versions are no longer available.');
    render(<Harness />);
    expect(await screen.findByRole('alert')).toHaveTextContent('Versions didn’t load');
    expect(screen.queryByRole('list')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Try versions again' }));
    expect(await screen.findByRole('button', { name: 'Show the preferred version · JPEG · Sam' })).toBeInTheDocument();
  });

  it('ignores a late response after moving to another photo', async () => {
    let resolve!: (value: typeof response) => void;
    jest.mocked(fetchWrapper.get).mockReturnValueOnce(new Promise((done) => { resolve = done; }))
      .mockResolvedValue({ ...response, data: [{ ...preferred, ulid: 'other-preferred', uploader: { id: 8, display_name: 'Lee' } }, { ...item, ulid: 'other' }], preferred_ulid: 'other-preferred' });
    const { rerender } = render(<Harness />);
    expect(screen.getByRole('status')).toHaveTextContent('Loading versions');
    rerender(<Harness shown={{ ...item, ulid: 'other' }} />);
    await screen.findByRole('button', { name: 'Show version 2 · HEIC · Alex' });
    await act(async () => { resolve(response); });
    expect(screen.getByRole('button', { name: 'Show version 2 · HEIC · Alex' })).toHaveAttribute('aria-current', 'true');
    expect(screen.queryByRole('button', { name: 'Show the preferred version · JPEG · Sam' })).toBeNull();
  });

  it('removes the strip if only one version remains accessible', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, meta: { ...meta, total: 1 }, data: [item] });
    render(<Harness />);
    await waitFor(() => expect(screen.queryByRole('status')).toBeNull());
    expect(screen.queryByLabelText('Photo versions')).toBeNull();
    expect(screen.getByTestId('line')).toBeEmptyDOMElement();
  });

  it('disables version selection while the concrete item is changing', async () => {
    const { rerender } = render(<Harness />);
    await screen.findByRole('button', { name: 'Show the preferred version · JPEG · Sam' });
    rerender(<Harness disabled />);
    expect(screen.getByRole('button', { name: 'Show the preferred version · JPEG · Sam' })).toBeDisabled();
  });

  it('shows a bordered version without its border, and others whole', async () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...response, data: [{ ...preferred, display_crop: crop }, { ...item, display_crop: null }] });
    render(<Harness />);

    const cropped = within(await screen.findByRole('button', { name: 'Show the preferred version · JPEG · Sam' })).getByTestId('cropped-image');
    expect(cropped).toHaveClass('h-10', 'w-10');
    expect(cropped.querySelector('img')).toHaveAttribute('src', '/thumb');
    const whole = screen.getByRole('button', { name: 'Show version 2 · HEIC · Alex' });
    expect(within(whole).queryByTestId('cropped-image')).toBeNull();
    expect(whole.querySelector('img')).toHaveAttribute('src', '/thumb');
  });

  it('describes known metadata absence without rendering raw EXIF fields', () => {
    render(<PhotoDetails item={{ ...item, photo_details: { width: null, height: null, metadata_known: true, has_gps: false, has_capture_time: false, has_camera: false } }} />);
    expect(screen.getByText('No capture, camera or location metadata detected')).toBeInTheDocument();
    expect(screen.getByText('HEIC · 1.0 KB')).toBeInTheDocument();
  });
});
