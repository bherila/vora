import { render, screen, within } from '@testing-library/react';

import { readInitialData } from '@/initialData';
import { UploadDestinationPicker } from '@/media/UploadDestinationPicker';

jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));

const wedding = { ulid: 'wedding', name: 'Wedding', visibility: 'specific' as const };
const family = { ulid: 'family', name: 'Family', shared: false };

describe('UploadDestinationPicker', () => {
  it('names the Library as the site does and keeps Events apart from collections', () => {
    jest.mocked(readInitialData).mockReturnValue({ instance: { preferences: { library_name: 'my_collection' } } });
    const { container } = render(<UploadDestinationPicker destination={{ kind: 'collection', ulid: null }} profile={false} events={[wedding]} collections={[family]} disabled={false} onChange={jest.fn()} />);
    const picker = screen.getByLabelText('Upload to');
    expect(within(picker).getAllByRole('option').map((option) => option.textContent)).toEqual(['Choose a collection or My collection (no collection)', 'Wedding', 'My collection (no collection)', 'Family']);
    expect(Array.from(container.querySelectorAll('optgroup')).map((group) => [group.label, Array.from(group.querySelectorAll('option')).map((option) => option.textContent)]))
      .toEqual([['Events', ['Wedding']], ['My collection', ['My collection (no collection)', 'Family']]]);
  });

  it('is not shown when the only Event is the only place to go', () => {
    jest.mocked(readInitialData).mockReturnValue({});
    render(<UploadDestinationPicker destination={{ kind: 'event', ulid: 'wedding' }} profile={false} events={[wedding]} collections={null} disabled={false} onChange={jest.fn()} />);
    expect(screen.queryByLabelText('Upload to')).toBeNull();
  });
});
