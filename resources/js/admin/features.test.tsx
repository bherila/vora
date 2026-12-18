import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { AdminFeaturesPage } from '@/admin/features';
import type { SiteFeaturesState } from '@/admin/site-features';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), putResponse: jest.fn() } }));

/** Keys and labels the page has never heard of: everything must come from the server. */
function state(overrides: Partial<SiteFeaturesState> = {}): SiteFeaturesState {
  return {
    revision: 4,
    saved: true,
    features: [
      { key: 'events', label: 'Events', description: 'Shared Event galleries.', pages: ['Events in the menu'], enabled: true, requires: [] },
      { key: 'profiles', label: 'Profiles', description: 'Personal profiles.', pages: ['People in the menu'], enabled: false, requires: [] },
      { key: 'stories', label: 'Stories', description: 'Written stories.', pages: ['Stories'], enabled: false, requires: ['profiles'] },
      { key: 'library', label: 'Library', description: 'A private place to save media.', pages: [], enabled: true, requires: [] },
      { key: 'brand_new', label: 'Brand new thing', description: 'Added in a later release.', pages: [], enabled: false, requires: [] },
    ],
    preferences: [
      {
        key: 'signed_in_home', label: 'Where signed-in people start', description: 'The page people land on.', feature: null, value: 'events',
        options: [
          { value: 'events', label: 'Events', requires: 'events', notice: null },
          { value: 'stories', label: 'Stories page', requires: 'stories', notice: null },
          { value: 'settings', label: 'Settings', requires: null, notice: null },
        ],
      },
      {
        key: 'library_access', label: 'Who can use the Library', description: 'Per account or everyone.', feature: 'library', value: 'per_account',
        options: [
          { value: 'per_account', label: 'Accounts an admin enables', requires: null, notice: null },
          { value: 'everyone', label: 'Everyone', requires: null, notice: 'Every account will be able to save and upload to its own Library, which uses storage.' },
        ],
      },
      {
        key: 'gallery_sort', label: 'Default order of Event galleries', description: 'People can still switch.', feature: 'events', value: 'taken',
        options: [
          { value: 'taken', label: 'Time taken', requires: null, notice: null },
          { value: 'recent', label: 'Recently uploaded', requires: null, notice: null },
        ],
      },
    ],
    changes: [
      { id: 2, at: '2026-12-18T10:00:00+00:00', actor: { id: 1, name: 'Ada Admin' }, source: 'admin', changes: [{ kind: 'feature', key: 'events', label: 'Events', from: 'Off', to: 'On' }] },
      { id: 1, at: '2026-12-17T10:00:00+00:00', actor: null, source: 'console', changes: [{ kind: 'preference', key: 'gallery_sort', label: 'Default order of Event galleries', from: 'Recently uploaded', to: 'Time taken' }] },
    ],
    ...overrides,
  };
}

async function renderPage(initial: SiteFeaturesState = state()) {
  jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: initial });
  render(<AdminFeaturesPage />);
  await screen.findByRole('checkbox', { name: 'Events' });
}

function summary() {
  return within(screen.getByRole('region', { name: 'Before you save' }));
}

beforeEach(() => {
  // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
  jest.mocked(fetchWrapper.get).mockReset();
  jest.mocked(fetchWrapper.putResponse).mockReset();
});

it('lists every feature the server sends with its description, dependencies and recent changes', async () => {
  await renderPage();

  expect(screen.getByRole('heading', { name: 'Features', level: 1 })).toBeInTheDocument();
  expect(screen.getByRole('checkbox', { name: 'Brand new thing' })).toHaveAttribute('aria-checked', 'false');
  expect(screen.getByRole('checkbox', { name: 'Events' })).toHaveAttribute('aria-checked', 'true');
  expect(screen.getByRole('checkbox', { name: 'Stories' })).toHaveAccessibleDescription('Written stories. Needs Profiles.');
  expect(screen.getByRole('checkbox', { name: 'Profiles' })).toHaveAccessibleDescription('Personal profiles. Needed by Stories.');
  // A preference for a feature that is on is offered; an option whose feature is off is not.
  expect(screen.getByRole('group', { name: 'Default order of Event galleries' })).toBeInTheDocument();
  expect(screen.getByRole('radio', { name: /Stories page/ })).toBeDisabled();
  expect(screen.getByText('No changes yet.')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled();

  const recent = within(screen.getByRole('region', { name: 'Recent changes' }));
  expect(recent.getByText('Ada Admin')).toBeInTheDocument();
  expect(recent.getByText('Events: Off → On')).toBeInTheDocument();
  expect(recent.getByText('An operator, from the command line')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Invites & signups' })).toHaveAttribute('href', '/admin/invites');
  expect(screen.getByRole('link', { name: 'Users' })).toHaveAttribute('href', '/admin/users');
});

it('explains a missing dependency and resolves it only when the admin chooses to', async () => {
  await renderPage();

  fireEvent.click(screen.getByRole('checkbox', { name: 'Stories' }));

  const conflicts = within(screen.getByRole('region', { name: 'Resolve before saving' }));
  expect(conflicts.getByText('Stories needs Profiles.')).toBeInTheDocument();
  expect(screen.getByRole('checkbox', { name: 'Profiles' })).toHaveAttribute('aria-checked', 'false');
  expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled();

  fireEvent.click(conflicts.getByRole('button', { name: 'Turn on Profiles' }));

  expect(screen.queryByRole('region', { name: 'Resolve before saving' })).toBeNull();
  expect(screen.getByRole('checkbox', { name: 'Profiles' })).toHaveAttribute('aria-checked', 'true');
  expect(summary().getByText('Stories turns on. Added to the site: Stories.')).toBeInTheDocument();
  expect(summary().getByText('Profiles turns on. Added to the site: People in the menu.')).toBeInTheDocument();
  expect(summary().getByText('Nothing is published or made discoverable: existing items keep their current audience.')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Save changes' })).toBeEnabled();

  // Turning the needed feature back off offers both ways out again.
  fireEvent.click(screen.getByRole('checkbox', { name: 'Profiles' }));
  fireEvent.click(within(screen.getByRole('region', { name: 'Resolve before saving' })).getByRole('button', { name: 'Turn off Stories' }));
  expect(screen.getByRole('checkbox', { name: 'Stories' })).toHaveAttribute('aria-checked', 'false');
  expect(screen.getByText('No changes yet.')).toBeInTheDocument();
});

it('summarizes what turning a feature off removes, the home fallback and that nothing is deleted', async () => {
  await renderPage();

  fireEvent.click(screen.getByRole('checkbox', { name: 'Events' }));

  expect(summary().getByText('Events turns off. Removed from the site: Events in the menu.')).toBeInTheDocument();
  expect(summary().getByText('Where signed-in people start: Events needs Events, so people get Settings until it is back on.')).toBeInTheDocument();
  expect(summary().getByText(/Nothing is deleted/)).toBeInTheDocument();
  expect(summary().getByText('Changes apply on everyone’s next page load.')).toBeInTheDocument();
  // The Event gallery order only matters with Events on.
  expect(screen.queryByRole('group', { name: 'Default order of Event galleries' })).toBeNull();
});

it('warns before opening the Library to every account', async () => {
  await renderPage();

  fireEvent.click(screen.getByRole('radio', { name: 'Everyone' }));

  expect(summary().getByText('Who can use the Library: Accounts an admin enables → Everyone.')).toBeInTheDocument();
  expect(summary().getByText('Every account will be able to save and upload to its own Library, which uses storage.')).toBeInTheDocument();
});

it('saves everything together against the loaded revision and announces the result', async () => {
  const saved = state({ revision: 5, preferences: state().preferences.map((row) => (row.key === 'gallery_sort' ? { ...row, value: 'recent' } : row)) });
  jest.mocked(fetchWrapper.putResponse).mockResolvedValue({ ok: true, status: 200, data: { success: true, message: 'Saved. Changes apply on everyone’s next page load.', data: saved } });
  await renderPage();

  fireEvent.click(screen.getByRole('radio', { name: 'Recently uploaded' }));
  fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

  await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('Saved. Changes apply on everyone’s next page load.'));
  expect(fetchWrapper.putResponse).toHaveBeenCalledWith('/api/admin/features', {
    revision: 4,
    features: { events: true, profiles: false, stories: false, library: true, brand_new: false },
    preferences: { signed_in_home: 'events', library_access: 'per_account', gallery_sort: 'recent' },
  });
  expect(screen.getByRole('radio', { name: 'Recently uploaded' })).toBeChecked();
  expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled();
});

it('refuses to overwrite a newer change and reloads on request', async () => {
  jest.mocked(fetchWrapper.putResponse).mockResolvedValue({ ok: false, status: 409, data: { success: false, message: 'Someone else changed these settings.' } });
  await renderPage();

  fireEvent.click(screen.getByRole('checkbox', { name: 'Brand new thing' }));
  fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

  const alert = await screen.findByRole('alert');
  expect(alert).toHaveTextContent('Someone changed these settings');
  expect(screen.getByRole('checkbox', { name: 'Brand new thing' })).toHaveAttribute('aria-disabled', 'true');
  expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled();

  jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: state({ revision: 6, features: state().features.map((row) => (row.key === 'profiles' ? { ...row, enabled: true } : row)) }) });
  fireEvent.click(within(alert).getByRole('button', { name: 'Reload settings' }));

  await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
  expect(screen.getByRole('checkbox', { name: 'Profiles' })).toHaveAttribute('aria-checked', 'true');
  expect(screen.getByRole('checkbox', { name: 'Brand new thing' })).toHaveAttribute('aria-checked', 'false');
  expect(fetchWrapper.get).toHaveBeenCalledTimes(2);
});

it('announces validation errors from the server', async () => {
  jest.mocked(fetchWrapper.putResponse).mockResolvedValue({
    ok: false,
    status: 422,
    data: { message: 'Invalid.', errors: { 'features.stories': ['Stories needs Profiles. Turn on Profiles as well, or leave Stories off.'] } },
  });
  await renderPage();

  fireEvent.click(screen.getByRole('checkbox', { name: 'Brand new thing' }));
  fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

  const alert = await screen.findByRole('alert');
  expect(alert).toHaveTextContent('Nothing was saved');
  expect(alert).toHaveTextContent('Stories needs Profiles. Turn on Profiles as well, or leave Stories off.');
  // The admin's choices stay on the page to fix and save again.
  expect(screen.getByRole('checkbox', { name: 'Brand new thing' })).toHaveAttribute('aria-checked', 'true');
});
