import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';
import { SaveToggle } from '@/library/SaveToggle';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), delete: jest.fn() } }));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));

function deferred<T>(): { promise: Promise<T>; resolve: (value: T) => void; reject: (error: unknown) => void } {
  let resolve: (value: T) => void = () => undefined;
  let reject: (error: unknown) => void = () => undefined;
  const promise = new Promise<T>((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
}

describe('SaveToggle', () => {
  beforeEach(() => { jest.resetAllMocks(); });

  it('saves optimistically, sends one request at a time, and offers Organize', async () => {
    const request = deferred<unknown>();
    jest.mocked(fetchWrapper.post).mockReturnValue(request.promise);
    render(<SaveToggle mediaUlid="photo" savedUlid={null} />);
    const button = screen.getByRole('button', { name: 'Save' });
    expect(button).toHaveAttribute('aria-pressed', 'false');
    fireEvent.click(button);
    expect(screen.getByRole('button', { name: 'Saved' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(screen.getByRole('button', { name: 'Saved' }));
    expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/library/save', { media_ulid: 'photo', collection_ulid: null });
    await act(async () => { request.resolve({ data: { ulid: 'item' } }); });
    expect(screen.getByRole('button', { name: 'Saved' })).toHaveAttribute('aria-pressed', 'true');
    expect(toast.success).toHaveBeenCalledWith('Saved privately to your Library.', expect.objectContaining({ action: expect.objectContaining({ label: 'Organize…' }) }));
  });

  it('returns to unsaved and says so when saving fails', async () => {
    jest.mocked(fetchWrapper.post).mockRejectedValue('Nope');
    render(<SaveToggle mediaUlid="photo" savedUlid={null} />);
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toHaveAttribute('aria-pressed', 'false'));
    expect(toast.error).toHaveBeenCalledWith('Couldn’t save it to your Library. Try again.');
  });

  it('removes an item that is in no collection without asking, and reverts on failure', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: { collection_ulids: [] } });
    jest.mocked(fetchWrapper.delete).mockRejectedValueOnce('Nope').mockResolvedValueOnce({ success: true });
    render(<SaveToggle mediaUlid="photo" savedUlid="item" labelled={false} />);
    // Icon only, but the button keeps its name.
    fireEvent.click(screen.getByRole('button', { name: 'Saved' }));
    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/library/items/item'));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Saved' })).toHaveAttribute('aria-pressed', 'true'));
    expect(toast.error).toHaveBeenCalledWith('Couldn’t remove it from your Library. Try again.');
    fireEvent.click(screen.getByRole('button', { name: 'Saved' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toHaveAttribute('aria-pressed', 'false'));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('keeps the save when collection membership cannot be checked', async () => {
    jest.mocked(fetchWrapper.get).mockRejectedValueOnce(new Error('Offline'));
    render(<SaveToggle mediaUlid="photo" savedUlid="item" />);
    fireEvent.click(screen.getByRole('button', { name: 'Saved' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('check collections')));
    expect(fetchWrapper.delete).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Saved' })).toHaveAttribute('aria-pressed', 'true');
  });

  it('asks before removing an item from a collection, and keeps it if you say so', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: { collection_ulids: ['a', 'b'] } });
    jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true });
    render(<SaveToggle mediaUlid="photo" savedUlid="item" />);
    fireEvent.click(screen.getByRole('button', { name: 'Saved' }));
    expect(await screen.findByRole('heading', { name: 'Remove from your Library?' })).toBeInTheDocument();
    expect(screen.getByText(/It’s in 2 collections, and removing it takes it out of them too/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Keep it' }));
    expect(fetchWrapper.delete).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Saved' })).toHaveAttribute('aria-pressed', 'true'));

    fireEvent.click(screen.getByRole('button', { name: 'Saved' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Remove' }));
    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/library/items/item'));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toHaveAttribute('aria-pressed', 'false'));
  });
});
