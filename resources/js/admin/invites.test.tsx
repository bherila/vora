import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { AdminInvitesPage } from '@/admin/invites';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), put: jest.fn(), post: jest.fn() } }));

const get = jest.mocked(fetchWrapper.get);
const put = jest.mocked(fetchWrapper.put);
const post = jest.mocked(fetchWrapper.post);

function response(minimum_age: number | null = 18, age_verification_required = false, issue_to_all_recipients = 12, provider_invite_rules = false) {
  return { success: true, data: { settings: { minimum_age, age_verification_required, provider_invite_rules }, issue_to_all_recipients, users: [] } };
}

async function openIssueConfirmation(quantity: string, expiry = ''): Promise<HTMLElement> {
  const button = await screen.findByRole('button', { name: 'Issue to all users' });
  await waitFor(() => expect(button).toBeEnabled());
  fireEvent.change(screen.getByLabelText('Quantity per user'), { target: { value: quantity } });
  fireEvent.change(screen.getByLabelText('Expires in (days)'), { target: { value: expiry } });
  fireEvent.click(button);

  return screen.findByRole('alertdialog');
}

beforeEach(() => {
  // Base UI uses PointerEvent when forwarding a checkbox label click; jsdom
  // supplies MouseEvent but does not implement PointerEvent.
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
  jest.clearAllMocks();
  get.mockResolvedValue(response());
  put.mockResolvedValue({ success: true });
});

it('loads policy and saves a younger minimum with separate manual verification', async () => {
  render(<AdminInvitesPage />);
  const minimum = await screen.findByLabelText('Minimum account age (years)');
  await waitFor(() => expect(screen.getByRole('button', { name: 'Save age settings' })).toBeEnabled());
  expect(minimum).toHaveValue(18);
  expect(screen.getByRole('checkbox', { name: 'Require administrator age verification' })).not.toBeChecked();
  fireEvent.change(minimum, { target: { value: '13' } });
  fireEvent.click(screen.getByRole('checkbox', { name: 'Require administrator age verification' }));
  get.mockResolvedValue(response(13, true));
  fireEvent.click(screen.getByRole('button', { name: 'Save age settings' }));
  // Only the age policy is saved: sign-ups and invites go through the identity provider.
  await waitFor(() => expect(put).toHaveBeenCalledWith('/api/admin/invites/settings', { minimum_age: 13, age_verification_required: true }));
  expect(await screen.findByText('Settings saved.')).toBeInTheDocument();
  expect(screen.queryByRole('checkbox', { name: 'Allow public sign-ups' })).not.toBeInTheDocument();
  expect(screen.queryByLabelText('Invites granted to each new user')).not.toBeInTheDocument();
  expect(screen.queryByText('Recent invites')).not.toBeInTheDocument();
});

it('sends null when No minimum age is chosen, without implicitly disabling verification', async () => {
  get.mockResolvedValue(response(13, true));
  render(<AdminInvitesPage />);
  await waitFor(() => expect(screen.getByLabelText('Minimum account age (years)')).toHaveValue(13));
  expect(screen.getByRole('checkbox', { name: 'No minimum age' })).not.toBeChecked();
  fireEvent.click(screen.getByRole('checkbox', { name: 'No minimum age' }));
  expect(screen.getByLabelText('Minimum account age (years)')).toBeDisabled();
  fireEvent.click(screen.getByRole('button', { name: 'Save age settings' }));
  await waitFor(() => expect(put).toHaveBeenCalledWith('/api/admin/invites/settings', expect.objectContaining({ minimum_age: null, age_verification_required: true })));
});

it('shows a saved No minimum age, and restores a number when it is switched off', async () => {
  get.mockResolvedValue(response(null));
  render(<AdminInvitesPage />);
  const none = await screen.findByRole('checkbox', { name: 'No minimum age' });
  await waitFor(() => expect(none).toBeChecked());
  expect(screen.getByLabelText('Minimum account age (years)')).toBeDisabled();
  expect(screen.getByText('Nobody is asked for a birth date. Changes also apply to existing accounts.')).toBeInTheDocument();

  fireEvent.click(none);
  expect(screen.getByLabelText('Minimum account age (years)')).toHaveValue(18);
  fireEvent.click(screen.getByRole('button', { name: 'Save age settings' }));
  await waitFor(() => expect(put).toHaveBeenCalledWith('/api/admin/invites/settings', expect.objectContaining({ minimum_age: 18 })));
});

it('refuses a blank minimum instead of treating it as no minimum', async () => {
  render(<AdminInvitesPage />);
  const minimum = await screen.findByLabelText('Minimum account age (years)');
  await waitFor(() => expect(screen.getByRole('button', { name: 'Save age settings' })).toBeEnabled());
  fireEvent.change(minimum, { target: { value: '' } });
  fireEvent.click(screen.getByRole('button', { name: 'Save age settings' }));
  expect(await screen.findByText('Enter a minimum age from 1 to 120, or choose No minimum age.')).toBeInTheDocument();
  expect(put).not.toHaveBeenCalled();
});

it('does not overwrite an unknown policy after settings fail to load', async () => {
  get.mockRejectedValue('Unavailable');
  render(<AdminInvitesPage />);
  expect(await screen.findByText('Unavailable')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Save age settings' })).toBeDisabled();
  expect(put).not.toHaveBeenCalled();
});

it('shows searchable referrals with local balances and account status', async () => {
  const page = response();
  get.mockResolvedValueOnce({ success: true, data: { ...page.data, users: [
    { id: 1, display_name: 'First', referrer_user_id: null, trusted_inviter: true, balance: 3 },
    { id: 2, display_name: 'Second', referrer_user_id: 1, is_banned: true, balance: 0 },
  ] } });
  render(<AdminInvitesPage />);
  expect(await screen.findByText('First')).toBeInTheDocument();
  expect(screen.getByText(/1 invited directly/)).toBeInTheDocument();
  expect(screen.getByText('Trusted')).toBeInTheDocument();
  expect(screen.getByText('Suspended')).toBeInTheDocument();
  expect(screen.getByText('3 invite(s)')).toBeInTheDocument();
  fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'first' } });
  expect(screen.queryByText('Second')).not.toBeInTheDocument();
});

it('confirms exactly who gets how many invites before issuing to everyone, and Cancel issues nothing', async () => {
  render(<AdminInvitesPage />);
  expect(await screen.findByText('12 people can receive invites.')).toBeInTheDocument();
  const dialog = await openIssueConfirmation('2', '30');

  expect(dialog).toHaveTextContent('Give 2 invites to each of 12 people?');
  expect(dialog).toHaveTextContent('Everyone who can receive invites and is not deactivated, disabled or suspended gets 2 invites added to their balance. No invitations are sent.');
  expect(dialog).toHaveTextContent('These invites expire in 30 days.');

  fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
  await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
  expect(post).not.toHaveBeenCalled();
});

it('issues to everyone only once confirmed', async () => {
  post.mockResolvedValue({ success: true, message: 'Issued 1 invite(s) to 12 user(s).' });
  render(<AdminInvitesPage />);
  const dialog = await openIssueConfirmation('1');

  expect(dialog).toHaveTextContent('Give 1 invite to each of 12 people?');
  expect(dialog).toHaveTextContent('These invites never expire.');
  fireEvent.click(within(dialog).getByRole('button', { name: 'Give 1 invite to 12 people' }));

  await waitFor(() => expect(post).toHaveBeenCalledWith('/api/admin/invites/issue', { quantity: 1, expires_in_days: null }));
  expect(await screen.findByText('Issued 1 invite(s) to 12 user(s).')).toBeInTheDocument();
  await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
});

it('explains that the provider applies the expiry to the whole allowance and paces the changes', async () => {
  get.mockResolvedValue(response(18, false, 45, true));
  render(<AdminInvitesPage />);
  const dialog = await openIssueConfirmation('3');

  expect(dialog).toHaveTextContent('Give 3 invites to each of 45 people?');
  expect(dialog).toHaveTextContent('Everyone who can receive invites, has signed in through the identity provider, and is not deactivated, disabled or suspended gets 3 invites added to their balance.');
  expect(dialog).toHaveTextContent("The identity provider applies the expiry to each person's whole allowance, so none of their invites will expire, including invites they already have.");
  expect(dialog).toHaveTextContent('Changes are queued at about 30 a minute, so this takes about 2 minutes.');
});

it('shows the server refusal when issuing to everyone is rate limited', async () => {
  post.mockRejectedValue('Invites can be issued to everyone 3 times an hour. Try again later.');
  render(<AdminInvitesPage />);
  const dialog = await openIssueConfirmation('1');
  fireEvent.click(within(dialog).getByRole('button', { name: 'Give 1 invite to 12 people' }));

  expect(await screen.findByText('Invites can be issued to everyone 3 times an hour. Try again later.')).toBeInTheDocument();
});

it('cannot issue to everyone when nobody can receive invites', async () => {
  get.mockResolvedValue(response(18, false, 0));
  render(<AdminInvitesPage />);

  expect(await screen.findByText('Nobody can receive invites right now.')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Issue to all users' })).toBeDisabled();
});
