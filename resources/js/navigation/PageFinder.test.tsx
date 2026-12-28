import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { PageFinder } from './PageFinder';
import { PageFinderDialog } from './PageFinderDialog';

const groups = [
  { label: 'Pages', pages: [
    { label: 'Événements', href: '/events', icon: 'calendar-days', count: 0 },
    { label: 'Messages', href: '/messages', icon: 'not-an-icon', count: 3 },
  ] },
  { label: 'Admin: People', pages: [{ label: 'Users', href: '/admin/users', icon: undefined, count: 0 }] },
];

const platform = jest.spyOn(navigator, 'platform', 'get');

beforeAll(() => {
  // cmdk measures its list and scrolls to the selected page; jsdom does neither.
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  Element.prototype.scrollIntoView = jest.fn();
});

beforeEach(() => {
  platform.mockReturnValue('Win32');
});

function names(): (string | null)[] {
  return screen.queryAllByRole('option').map((option) => option.textContent);
}

describe('PageFinder', () => {
  it('opens and closes with Ctrl+K', async () => {
    render(<PageFinder groups={groups} />);
    // False: the browser's own Ctrl+K does not run as well.
    expect(fireEvent.keyDown(document.body, { key: 'k', ctrlKey: true })).toBe(false);
    expect(await screen.findByRole('dialog', { name: 'Go to a page' })).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('combobox')).toHaveFocus());

    fireEvent.keyDown(screen.getByRole('combobox'), { key: 'k', ctrlKey: true });
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  });

  it('uses Command on a Mac, where Control+K edits text', async () => {
    platform.mockReturnValue('MacIntel');
    render(<PageFinder groups={groups} />);
    expect(screen.getByRole('button', { name: 'Go to a page' })).toHaveAttribute('aria-keyshortcuts', 'Meta+K');

    expect(fireEvent.keyDown(document.body, { key: 'k', ctrlKey: true })).toBe(true);
    expect(fireEvent.keyDown(document.body, { key: 'k', metaKey: true })).toBe(false);
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
  });

  it('opens from the button', async () => {
    render(<PageFinder groups={groups} />);
    fireEvent.click(screen.getByRole('button', { name: 'Go to a page' }));

    expect(await screen.findByRole('dialog')).toBeInTheDocument();
  });

  it('leaves the shortcut alone while another dialog is open', async () => {
    render(<><div data-slot="dialog-content" /><PageFinder groups={groups} /></>);
    expect(fireEvent.keyDown(document.body, { key: 'k', ctrlKey: true })).toBe(true);
    await act(async () => { await Promise.resolve(); });

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });
});

describe('PageFinderDialog', () => {
  function renderDialog() {
    const navigate = jest.fn();
    const onOpenChange = jest.fn();
    render(<PageFinderDialog groups={groups} open onOpenChange={onOpenChange} navigate={navigate} />);

    return { navigate, onOpenChange, type: (value: string) => fireEvent.change(screen.getByRole('combobox'), { target: { value } }) };
  }

  it('groups the pages, with what waits in each', () => {
    renderDialog();

    expect(names()).toHaveLength(3);
    expect(within(screen.getByRole('group', { name: 'Admin: People' })).getByRole('option', { name: 'Users' })).toBeInTheDocument();
    expect(screen.getByRole('option', { name: /^Messages\s*3/ })).toBeInTheDocument();
  });

  it('finds a page without its accents, and by its group', () => {
    const { type } = renderDialog();
    type('evenements');
    expect(names()).toEqual(['Événements']);

    type('admin');
    expect(names()).toEqual(['Users']);

    // Scattered through "Événements", which is not what anyone means by it.
    type('nmt');
    expect(names()).toEqual([]);
    expect(screen.getByText('No page has that name.')).toBeInTheDocument();
  });

  it('opens the selected page with Enter', () => {
    const { navigate, onOpenChange, type } = renderDialog();
    type('user');
    fireEvent.keyDown(screen.getByRole('combobox'), { key: 'Enter' });

    expect(onOpenChange).toHaveBeenCalledWith(false);
    expect(navigate).toHaveBeenCalledWith('/admin/users');
  });
});
