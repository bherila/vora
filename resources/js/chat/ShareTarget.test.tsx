import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { chatApi } from '@/chat/api';
import { uploadAttachment } from '@/chat/Photos';
import { ShareTarget } from '@/chat/ShareTarget';
import { readInitialData } from '@/initialData';

jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));

jest.mock('@/chat/api', () => ({ ATTACHMENT_BODY: 'Private attachment', chatApi: { conversations: jest.fn(), send: jest.fn() } }));
jest.mock('@/chat/Photos', () => ({ uploadAttachment: jest.fn() }));

it('requires an eligible recipient and confirmation before uploading, then retries the same message', async () => {
  jest.mocked(readInitialData).mockReturnValue({ instance: { modules: { library: false } } });
  const file = new File(['test'], 'pic.jpg', { type: 'image/jpeg' });
  (chatApi.conversations as jest.Mock).mockResolvedValue({ data: [
    { id: 'a', may_send: true, other_user: { display_name: 'Alex' } },
    { id: 'b', may_send: false, other_user: { display_name: 'Blair' } },
  ], next_cursor: null });
  (uploadAttachment as jest.Mock).mockResolvedValue('photo');
  (chatApi.send as jest.Mock).mockRejectedValue(new Error('offline'));
  jest.spyOn(globalThis.crypto, 'randomUUID').mockReturnValue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
  render(<ShareTarget file={file} onUpload={jest.fn()} />);
  await screen.findByText('Alex');
  expect(screen.queryByText('Blair')).not.toBeInTheDocument();
  expect(screen.getByText('Send privately')).toBeDisabled();
  fireEvent.change(screen.getByRole('combobox'), { target: { value: 'a' } });
  expect(screen.queryByText(/Library/)).toBeNull();
  expect(screen.getByText(/Screenshots and downloads/)).toBeInTheDocument();
  expect(uploadAttachment).not.toHaveBeenCalled();
  fireEvent.click(screen.getByText('Send to Alex'));
  await screen.findByRole('alert');
  fireEvent.click(screen.getByText('Send to Alex'));
  await waitFor(() => expect(chatApi.send).toHaveBeenCalledTimes(2));
  expect(uploadAttachment).toHaveBeenCalledTimes(1);
  expect((chatApi.send as jest.Mock).mock.calls[0]).toEqual((chatApi.send as jest.Mock).mock.calls[1]);
});

it('cancels the upload before any message is sent', async () => {
  jest.mocked(readInitialData).mockReturnValue({ instance: { modules: { library: false } } });
  (chatApi.conversations as jest.Mock).mockResolvedValue({ data: [{ id: 'a', may_send: true, other_user: { display_name: 'Alex' } }], next_cursor: null });
  (chatApi.send as jest.Mock).mockReset();
  (uploadAttachment as jest.Mock).mockReset().mockImplementationOnce((_thread: string, _file: File, progress: (text: string) => void, signal: AbortSignal) => {
    progress('Uploading 10%');
    return new Promise((_resolve, reject) => signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError'))));
  });
  render(<ShareTarget file={new File(['test'], 'pic.jpg', { type: 'image/jpeg' })} onUpload={jest.fn()} />);
  await screen.findByText('Alex');
  fireEvent.change(screen.getByRole('combobox'), { target: { value: 'a' } });
  fireEvent.click(screen.getByText('Send to Alex'));
  fireEvent.click(await screen.findByRole('button', { name: 'Cancel upload' }));
  expect(await screen.findByText('Upload canceled. No message sent.')).toBeInTheDocument();
  expect(screen.queryByRole('alert')).toBeNull();
  expect(chatApi.send).not.toHaveBeenCalled();
  expect(screen.getByRole('combobox')).toBeEnabled();
});
