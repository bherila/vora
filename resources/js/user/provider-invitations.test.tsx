import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { type InvitationRow, type InvitationsData, type InviteLinkRow, ProviderInvitationsPage } from './provider-invitations';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn() } }));

const sent: InvitationRow = { id: 3, email: 'guest@example.test', status: 'pending', email_sent: true, expires_at: '2026-11-03T12:00:00Z', created_at: '2026-10-27T12:00:00Z', invited_by: 'Avery', admin_right: null };
const admin: InvitationsData = { is_admin: true, can_grant_admin: true, balance: null, can_invite: true, links_available: false, group_links_available: true, links: [], invitations: [] };
const member: InvitationsData = { ...admin, is_admin: false, can_grant_admin: false, balance: 2, links_available: true };
const link: InviteLinkRow = { id: 9, status: 'active', url: 'https://app.example.test/join/ABCD-EFGH', expires_at: '2026-11-03T12:00:00Z', created_at: '2026-10-27T12:00:00Z', invited_by: null };

describe('ProviderInvitationsPage', () => {
  // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
  beforeAll(() => Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent }));

  beforeEach(() => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: { ...admin, invitations: [sent] } });
  });

  it('keeps group links out of the member view', () => {
    render(<ProviderInvitationsPage initial={member} />);
    expect(screen.queryByText('Group links')).not.toBeInTheDocument();
  });

  it('reserves within the balance, shows the address once and cancels a group link', async () => {
    const api = '/api/admin/group-invite-links';
    const info = { ...admin, links_available: true, balance: 4 };
    const made = { id: 17, label: 'Friends', uses: 0, max_uses: 3, expires_at: link.expires_at, status: 'active' };
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce({ success: true, data: { links: [] } })
      .mockResolvedValue({ success: true, data: info });
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { link: made, url: link.url } })
      .mockResolvedValueOnce({ success: true, data: { link: { ...made, status: 'revoked' } } });
    render(<ProviderInvitationsPage initial={info} />);
    fireEvent.click(screen.getByRole('button', { name: 'Group links' }));
    const count = await screen.findByLabelText('Number of people');
    expect(count).toHaveAttribute('max', '4');
    fireEvent.change(count, { target: { value: '3' } });
    fireEvent.change(screen.getByLabelText('Group name (optional)'), { target: { value: 'Friends' } });
    fireEvent.click(screen.getByRole('button', { name: 'Create group link' }));
    expect(await screen.findByLabelText('Group link')).toHaveValue(link.url);
    expect(fetchWrapper.post).toHaveBeenCalledWith(api, { label: 'Friends', max_uses: 3, expires_in_days: 30 });
    expect(screen.getByText('0 of 3 joined')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Cancel link' })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: 'Cancel link' }));
    fireEvent.click(screen.getByRole('button', { name: 'Confirm cancellation' }));
    expect(await screen.findByText('Cancelled')).toBeInTheDocument();
    expect(screen.queryByLabelText('Group link')).not.toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenCalledWith(api + '/17/revoke', {});
  });

  it('sends an invitation, shows its link once, and lists it', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: { invitation: sent, link: 'https://id.example.test/invitations/secret' } });
    render(<ProviderInvitationsPage initial={admin} />);
    expect(screen.getByText('Administrators can invite anyone.')).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('Email address'), { target: { value: 'guest@example.test' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send invitation' }));

    expect(await screen.findByLabelText('Invitation link')).toHaveValue('https://id.example.test/invitations/secret');
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/invitations', { email: 'guest@example.test' });
    expect(screen.getByText(/Invitation emailed to guest@example.test/)).toBeInTheDocument();
    const row = await screen.findByRole('listitem');
    expect(row).toHaveTextContent('guest@example.test');
    expect(row).toHaveTextContent(/Expires .+ · Invited by Avery/);
    expect(screen.getByLabelText('Email address')).toHaveValue('');
  });

  it('offers the administrator choice unticked, sends it once, and marks the invitation', async () => {
    const chosen: InvitationRow = { ...sent, admin_right: 'requested' };
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: { invitation: chosen, link: 'https://id.example.test/invitations/secret' } });
    jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: { ...admin, invitations: [chosen] } });
    render(<ProviderInvitationsPage initial={admin} />);
    const choice = screen.getByRole('checkbox', { name: 'Make this person an administrator' });
    expect(choice).not.toBeChecked();
    expect(choice).toHaveAccessibleDescription('When they join, they can manage people, content and settings for this whole site.');

    fireEvent.click(choice);
    fireEvent.change(screen.getByLabelText('Email address'), { target: { value: 'guest@example.test' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send invitation' }));

    expect(await screen.findByText('Will be an administrator')).toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/invitations', { email: 'guest@example.test', grants_admin: true });
    // The next invitation starts without it.
    expect(choice).not.toBeChecked();
  });

  it('changes the choice on a pending invitation', async () => {
    const chosen: InvitationRow = { ...sent, admin_right: 'requested' };
    jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true, data: { invitation: chosen } });
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce({ success: true, data: { ...admin, invitations: [chosen] } });
    render(<ProviderInvitationsPage initial={{ ...admin, invitations: [sent] }} />);

    fireEvent.click(screen.getByRole('button', { name: 'Make administrator' }));
    expect(await screen.findByText('Will be an administrator')).toBeInTheDocument();
    expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/invitations/3/administrator', { grants_admin: true });

    fireEvent.click(screen.getByRole('button', { name: 'Don’t make administrator' }));
    await waitFor(() => expect(screen.queryByText('Will be an administrator')).not.toBeInTheDocument());
    expect(fetchWrapper.patch).toHaveBeenLastCalledWith('/api/invitations/3/administrator', { grants_admin: false });
  });

  it('shows the saved choice when the list cannot be refreshed', async () => {
    jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true, data: { invitation: { ...sent, admin_right: 'requested' } } });
    jest.mocked(fetchWrapper.get).mockRejectedValueOnce('Unavailable');
    render(<ProviderInvitationsPage initial={{ ...admin, invitations: [sent] }} />);

    fireEvent.click(screen.getByRole('button', { name: 'Make administrator' }));
    expect(await screen.findByText('Will be an administrator')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Don’t make administrator' })).toBeEnabled();
  });

  it('shows what came of the choice, and offers it only while an invitation is pending', () => {
    const rows: InvitationRow[] = [
      { ...sent, id: 1, status: 'accepted', admin_right: 'granted' },
      { ...sent, id: 2, status: 'accepted', admin_right: 'declined' },
      { ...sent, id: 3, status: 'expired', admin_right: 'requested' },
    ];
    render(<ProviderInvitationsPage initial={{ ...admin, invitations: rows }} />);

    expect(screen.getByText('Administrator')).toBeInTheDocument();
    expect(screen.getByText('Not made an administrator')).toBeInTheDocument();
    expect(screen.getByText('Will be an administrator')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /ake administrator/ })).not.toBeInTheDocument();
  });

  it('never offers the choice to someone who is not an administrator', () => {
    render(<ProviderInvitationsPage initial={{ ...member, invitations: [sent] }} />);
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Make administrator' })).not.toBeInTheDocument();
  });

  it('disables sending for someone without invites', async () => {
    render(<ProviderInvitationsPage initial={{ ...member, balance: 0, can_invite: false }} />);
    expect(screen.getByText(/You have no invites available right now/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Send invitation' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Make a link' })).toBeDisabled();
  });

  it('keeps the provider message when a revoke is refused', async () => {
    jest.mocked(fetchWrapper.post).mockRejectedValue('This invitation was already accepted.');
    render(<ProviderInvitationsPage initial={{ ...admin, invitations: [sent] }} />);

    fireEvent.click(screen.getByRole('button', { name: 'Revoke' }));
    expect(await screen.findByText('This invitation was already accepted.')).toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/invitations/3/revoke', {});
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/invitations'));
  });

  it('makes a link to share and lists it with its address', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: { link } });
    jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: { ...member, balance: 1, links: [link] } });
    render(<ProviderInvitationsPage initial={member} />);

    fireEvent.click(screen.getByRole('button', { name: 'Make a link' }));

    expect(await screen.findByLabelText('Invite link')).toHaveValue(link.url);
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/invite-links', {});
    expect(screen.getByText('Invites available: 1')).toBeInTheDocument();
    expect(screen.queryByLabelText('Invitation link')).not.toBeInTheDocument();
  });

  it('cancels a link, and offers neither its address nor cancelling once it is over', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: { link } });
    jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: { ...member, links: [{ ...link, status: 'revoked', url: null }] } });
    render(<ProviderInvitationsPage initial={{ ...member, links: [link] }} />);

    fireEvent.click(screen.getByRole('button', { name: 'Cancel link' }));

    expect(await screen.findByText('Cancelled')).toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/invite-links/9/cancel', {});
    expect(screen.queryByLabelText('Invite link')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Cancel link' })).not.toBeInTheDocument();
  });

  it('does not offer links where the provider does not allow them', () => {
    render(<ProviderInvitationsPage initial={admin} />);
    expect(screen.queryByRole('button', { name: 'Make a link' })).not.toBeInTheDocument();
  });
});
