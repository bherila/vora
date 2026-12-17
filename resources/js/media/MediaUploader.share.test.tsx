import { render, screen, waitFor, within } from '@testing-library/react';
import { StrictMode } from 'react';

import { UploaderHarness } from './mediaUploaderTestUtils';

jest.mock('@/initialData', () => ({ readInitialData: () => ({}) }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/components/media/FileDropzone', () => ({
  FileDropzone: ({ files }: { files: File[] }) => <ul aria-label="Queued files">{files.map((file) => <li key={file.name}>{file.name}</li>)}</ul>,
}));

const events = [{ ulid: 'event-one', name: 'Reception', visibility: 'everyone' as const }];

describe('MediaUploader shared files', () => {
  it('queues each shared selection once when React replays mounting effects', () => {
    const shared = [new File(['photo'], 'shared.jpg', { type: 'image/jpeg' })];
    render(<StrictMode><UploaderHarness sharedFiles={shared} /></StrictMode>);
    expect(within(screen.getByRole('list', { name: 'Queued files' })).getAllByRole('listitem')).toHaveLength(1);
  });

  it('queues files shared from another app when they arrive, and nothing before', async () => {
    const destination = { kind: 'event', ulid: null } as const;
    const { rerender } = render(<UploaderHarness destination={destination} events={events} sharedFiles={[]} />);
    expect(within(screen.getByRole('list', { name: 'Queued files' })).queryAllByRole('listitem')).toHaveLength(0);

    const shared = [new File(['a'], 'IMG_0001.HEIC', { type: 'image/heic' }), new File(['b'], 'IMG_0002.MOV', { type: 'video/quicktime' })];
    rerender(<UploaderHarness destination={destination} events={events} sharedFiles={shared} />);
    // A still and a movie together are checked for a Live Photo pair first.
    await waitFor(() => expect(screen.getByRole('list', { name: 'Queued files' })).toHaveTextContent('IMG_0001.HEICIMG_0002.MOV'));
    // The share lands on Events with no event chosen yet: nothing uploads until one is.
    expect(screen.getByLabelText('Upload to')).toHaveValue('');
    expect(screen.getByRole('button', { name: 'Upload' })).toBeDisabled();
  });
});
