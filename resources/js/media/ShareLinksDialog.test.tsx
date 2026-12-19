import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import { type ShareLink, ShareLinksDialog } from '@/media/ShareLinksDialog';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), delete: jest.fn() } }));
jest.mock('sonner', () => ({ toast: { success: jest.fn() } }));

function link(overrides: Partial<ShareLink> = {}): ShareLink {
  return {
    ulid: 'L1',
    url: 'https://vora.example/s/token',
    expires_at: '2026-12-14T00:00:00Z',
    revoked_at: null,
    active: true,
    view_count: 2,
    last_viewed_at: null,
    created_at: '2026-12-07T00:00:00Z',
    created_by: { display_name: 'Me', is_self: true },
    ...overrides,
  };
}

describe('ShareLinksDialog', () => {
  const writeText = jest.fn().mockResolvedValue(undefined);

  beforeEach(() => {
    jest.resetAllMocks();
    writeText.mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
  });

  it('creates a link with the chosen expiry and copies it', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [], meta: { can_create: true, expiry_days: [1, 7, 30], default_expiry_days: 7 } });
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: link({ ulid: 'NEW', url: 'https://vora.example/s/new' }) });

    render(<ShareLinksDialog mediaUlid="M1" open onOpenChange={jest.fn()} />);

    const week = await screen.findByRole('button', { name: '7 days' });
    expect(week).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(screen.getByRole('button', { name: '30 days' }));
    fireEvent.click(screen.getByRole('button', { name: 'Create and copy link' }));

    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/media/by-ulid/M1/share-links', { expires_in_days: 30 }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith('https://vora.example/s/new'));
    expect(screen.getByDisplayValue('https://vora.example/s/new')).toBeInTheDocument();
  });

  it('explains preview retention and resets the choice for each new link', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [], meta: { can_create: true, can_include_preview: true, expiry_days: [7], default_expiry_days: 7 } });
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: link({ include_preview: true }) });
    render(<ShareLinksDialog mediaUlid="M1" open onOpenChange={jest.fn()} />);
    const toggle = await screen.findByRole('checkbox', { name: /Show a link preview.*keep the title and thumbnail/ });
    expect(toggle).not.toBeChecked();
    fireEvent.click(toggle);
    fireEvent.click(screen.getByRole('button', { name: 'Create and copy link' }));
    await waitFor(() => expect(toggle).not.toBeChecked());
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/media/by-ulid/M1/share-links', { expires_in_days: 7, include_preview: true });
    expect(screen.getByText(/Link preview · Expires/)).toBeInTheDocument();
  });

  it('requires a fresh opt-in for each Live Photo link', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [], meta: { can_create: true, can_include_live: true, expiry_days: [7], default_expiry_days: 7 } });
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: link({ include_live: true }) });
    render(<ShareLinksDialog mediaUlid="M1" open onOpenChange={jest.fn()} />);
    const toggle = await screen.findByRole('checkbox', { name: /Include Live Photo playback/ });
    expect(toggle).not.toBeChecked();
    fireEvent.click(toggle);
    fireEvent.click(screen.getByRole('button', { name: 'Create and copy link' }));
    await waitFor(() => expect(toggle).not.toBeChecked());
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/media/by-ulid/M1/share-links', { expires_in_days: 7, include_live: true });
    expect(screen.getByText(/Live Photo · Expires/)).toBeInTheDocument();
  });

  it('lists links it cannot copy and revokes them', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({
      data: [link({ url: null, created_by: { display_name: 'Friend', is_self: false } })],
      meta: { can_create: false, expiry_days: [1, 7, 30], default_expiry_days: 7 },
    });
    jest.mocked(fetchWrapper.delete).mockResolvedValue({ data: link({ url: null, active: false, revoked_at: '2026-12-08T00:00:00Z', created_by: { display_name: 'Friend', is_self: false } }) });

    render(<ShareLinksDialog mediaUlid="M1" open onOpenChange={jest.fn()} />);

    expect(await screen.findByText(/Created by Friend/)).toBeInTheDocument();
    expect(screen.getByText('You cannot create a public link to this item now.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Copy' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Revoke' }));

    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/share-links/L1'));
    expect(await screen.findByText(/Revoked/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Revoke' })).toBeNull();
  });

  it('shows a refusal from the server', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [], meta: { can_create: true, expiry_days: [1, 7, 30], default_expiry_days: 7 } });
    jest.mocked(fetchWrapper.post).mockRejectedValue('Revoke an existing link before creating another.');

    render(<ShareLinksDialog mediaUlid="M1" open onOpenChange={jest.fn()} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Create and copy link' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Revoke an existing link before creating another.');
  });
});
