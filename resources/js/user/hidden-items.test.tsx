import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';
import { HiddenItemsPage } from '@/user/hidden-items';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), delete: jest.fn() } }));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), info: jest.fn(), error: jest.fn() } }));

function entry(ulid: string, over: Record<string, unknown> = {}, media: Record<string, unknown> = {}) {
  return {
    ulid, whole_photo: true, versions: 1, hidden_at: '2026-12-20T12:00:00+00:00', ...over,
    media: { ulid: `media-${ulid}`, type: 'photo', title: `Photo ${ulid}`, href: `/events?media=media-${ulid}`, event: { name: 'Reunion', timezone: 'UTC' }, taken_at: '2026-10-24T16:32:00+00:00', uploader: 'Sam', display_crop: null, thumbnail_url: `/thumb-${ulid}.jpg`, ...media },
  };
}

function answer(...data: unknown[]) {
  return { data, meta: { current_page: 1, per_page: 24, total: data.length, has_more: false } };
}

beforeEach(() => { jest.resetAllMocks(); });

it('explains how to hide something when nothing is hidden', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue(answer());
  render(<HiddenItemsPage />);
  expect(await screen.findByText('Nothing hidden')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Show previews' })).toBeNull();
});

it('blurs previews until asked, and says how much of a photo each entry covers', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue(answer(
    entry('a', { whole_photo: false }), entry('b', { versions: 3 }), entry('c', {}, { type: 'video', title: null }),
  ));
  const { container } = render(<HiddenItemsPage />);
  expect(await screen.findByRole('link', { name: 'Open Photo a' })).toHaveAttribute('href', '/events?media=media-a');
  expect(screen.getAllByText('One version')).toHaveLength(1);
  expect(screen.getAllByText('All versions')).toHaveLength(1);
  expect(screen.getByRole('button', { name: 'Unhide Video by Sam' })).toBeInTheDocument();
  expect(container.querySelectorAll('img.blur-xl')).toHaveLength(3);
  fireEvent.click(screen.getByRole('button', { name: 'Show previews' }));
  expect(container.querySelectorAll('img.blur-xl')).toHaveLength(0);
  expect(screen.getByRole('button', { name: 'Blur previews' })).toBeInTheDocument();
});

it('unhides, moves focus to the next card, and Undo hides the same thing again in place', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue(answer(entry('a', { whole_photo: false }), entry('b')));
  jest.mocked(fetchWrapper.delete).mockResolvedValue({});
  jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { ulid: 'again', whole_photo: false, next_ulid: null } });
  render(<HiddenItemsPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Unhide Photo a' }));
  await waitFor(() => expect(screen.queryByRole('button', { name: 'Unhide Photo a' })).toBeNull());
  expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/hidden-items/a');
  expect(screen.getByRole('button', { name: 'Unhide Photo b' })).toHaveFocus();
  expect(screen.getByText('1 hidden')).toBeInTheDocument();

  const [message, options] = jest.mocked(toast.success).mock.calls[0] as unknown as [string, { action: { onClick: () => void } }];
  expect(message).toBe('Version back in your view.');
  options.action.onClick();
  await screen.findByRole('button', { name: 'Unhide Photo a' });
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/hidden-items', { media: 'media-a', scope: 'version' });
  expect(screen.getAllByRole('button', { name: /^Unhide/ }).map((button) => button.getAttribute('aria-label'))).toEqual(['Unhide Photo a', 'Unhide Photo b']);
});

it('moves focus to the heading when the last card goes', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue(answer(entry('a')));
  jest.mocked(fetchWrapper.delete).mockResolvedValue({});
  render(<HiddenItemsPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Unhide Photo a' }));
  expect(await screen.findByText('Nothing hidden')).toBeInTheDocument();
  expect(screen.getByRole('heading', { name: 'Hidden items' })).toHaveFocus();
});

it('keeps the card and says why when Unhide fails', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue(answer(entry('a')));
  jest.mocked(fetchWrapper.delete).mockRejectedValue('Server error');
  render(<HiddenItemsPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Unhide Photo a' }));
  await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Server error'));
  expect(screen.getByRole('button', { name: 'Unhide Photo a' })).toBeEnabled();
});

it('skips nothing when a page shrank before Show more', async () => {
  const all = Array.from({ length: 30 }, (_, index) => entry(String(index)));
  let hidden = all;
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
    const page = Number(new URL(url, 'http://localhost').searchParams.get('page'));
    return { data: hidden.slice((page - 1) * 24, page * 24), meta: { current_page: page, per_page: 24, total: hidden.length, has_more: hidden.length > page * 24 } };
  });
  jest.mocked(fetchWrapper.delete).mockImplementation(async (url) => { hidden = hidden.filter(({ ulid }) => url !== `/api/hidden-items/${ulid}`); return {}; });
  render(<HiddenItemsPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Unhide Photo 3' }));
  await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(23));
  fireEvent.click(screen.getByRole('button', { name: 'Show more' }));
  await screen.findByRole('button', { name: 'Unhide Photo 24' });
  fireEvent.click(await screen.findByRole('button', { name: 'Show more' }));
  await waitFor(() => expect(screen.getAllByRole('listitem')).toHaveLength(29));
  expect(screen.queryByRole('button', { name: 'Show more' })).toBeNull();
});

it('takes one change at a time, so a second Unhide or a page cannot undo the first', async () => {
  let finish = (): void => {};
  jest.mocked(fetchWrapper.get).mockResolvedValue({ ...answer(entry('a'), entry('b')), meta: { current_page: 1, per_page: 24, total: 30, has_more: true } });
  jest.mocked(fetchWrapper.delete).mockImplementation(() => new Promise((resolve) => { finish = () => resolve({}); }));
  render(<HiddenItemsPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Unhide Photo a' }));
  expect(screen.getByRole('button', { name: 'Unhide Photo b' })).toBeDisabled();
  expect(screen.getByRole('button', { name: 'Show more' })).toBeDisabled();
  finish();
  await waitFor(() => expect(screen.getByRole('button', { name: 'Unhide Photo b' })).toBeEnabled());
  expect(screen.getByText('29 hidden')).toBeInTheDocument();

  // While the next page loads, nothing can be unhidden under it.
  jest.mocked(fetchWrapper.get).mockImplementation(() => new Promise(() => {}));
  fireEvent.click(screen.getByRole('button', { name: 'Show more' }));
  expect(screen.getByRole('button', { name: 'Unhide Photo b' })).toBeDisabled();
});

it('says when the item stays hidden by another entry', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue(answer(entry('a', { whole_photo: false }), entry('b')));
  jest.mocked(fetchWrapper.delete).mockResolvedValue({ data: { still_hidden: { ulid: 'b', whole_photo: true } } });
  render(<HiddenItemsPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Unhide Photo a' }));
  await waitFor(() => expect(toast.info).toHaveBeenCalledWith('Still hidden: you also hid the whole photo.', expect.anything()));
  expect(toast.success).not.toHaveBeenCalled();
});
