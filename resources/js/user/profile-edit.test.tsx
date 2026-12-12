import { act, fireEvent, render, screen } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { ProfileEditPage } from './profile-edit';

// The real location editor; the identity form is a stand-in that reports
// unsaved changes on demand.
jest.mock('@/initialData', () => ({
  readInitialData: () => {
    const el = document.getElementById('initial-data');
    return el?.textContent ? JSON.parse(el.textContent) : {};
  },
}));
jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: jest.fn(() => Promise.resolve({ data: [] })),
    post: jest.fn(() => Promise.resolve({})),
    put: jest.fn(),
    patch: jest.fn(() => Promise.resolve({})),
    delete: jest.fn(() => Promise.resolve({})),
  },
}));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));
jest.mock('@/user/profile-identity-editor', () => ({
  ProfileIdentityEditor: ({ onDirtyChange }: { onDirtyChange?: (dirty: boolean) => void }) => (
    <button type="button" onClick={() => onDirtyChange?.(true)}>Fake edit profile</button>
  ),
}));

const mocked = fetchWrapper as jest.Mocked<typeof fetchWrapper>;
const portland = { id: 1, name: 'Portland', region: 'Oregon', country_code: 'US', country_name: 'United States', label: 'Portland, Oregon, United States' };

function setInitialData(profileEditable: Record<string, unknown> | null = {
  name: 'Ben', email: 'ben@example.com', display_name: 'Ben', bio: null, pronouns: null, gender: null, gender_other: null,
  user_type: null, user_type_other: null, preferred_user_types: [], preferred_genders: [], profile_audience: 'everyone',
  audience_user_ids: [], can_manage_interests: false,
  location: { place: portland, country_audience: 'everyone', city_audience: 'everyone' },
}): void {
  document.body.innerHTML = '<script id="initial-data" type="application/json"></script>';
  const el = document.getElementById('initial-data');
  if (el) el.textContent = JSON.stringify({ profileEditable });
}

function clickBack(): boolean {
  const link = screen.getByRole('link', { name: '← Back to profile' });
  // fireEvent returns false when a handler called preventDefault.
  return fireEvent.click(link);
}

describe('Edit profile page', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    window.confirm = jest.fn(() => false);
  });

  it('renders the profile and location editors with a link back to the profile', () => {
    setInitialData();
    render(<ProfileEditPage />);

    expect(screen.getByRole('heading', { level: 1, name: 'Edit profile' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: '← Back to profile' })).toHaveAttribute('href', '/me');
    expect(screen.getByRole('button', { name: 'Fake edit profile' })).toBeInTheDocument();
    expect(screen.getByLabelText<HTMLSelectElement>('Who can see your country').value).toBe('everyone');
  });

  it('shows an error instead of the editors when the profile could not be loaded', () => {
    setInitialData(null);
    render(<ProfileEditPage />);

    expect(screen.getByRole('alert')).toHaveTextContent('Your profile could not be loaded.');
    expect(screen.queryByRole('button', { name: 'Fake edit profile' })).toBeNull();
  });

  it('leaves without asking when nothing changed', () => {
    setInitialData();
    render(<ProfileEditPage />);

    expect(clickBack()).toBe(true);
    expect(window.confirm).not.toHaveBeenCalled();
  });

  it('asks before leaving with unsaved profile changes, and stays when declined', () => {
    setInitialData();
    render(<ProfileEditPage />);

    fireEvent.click(screen.getByRole('button', { name: 'Fake edit profile' }));
    expect(clickBack()).toBe(false);
    expect(window.confirm).toHaveBeenCalledWith('Discard your unsaved profile changes?');

    (window.confirm as jest.Mock).mockReturnValue(true);
    expect(clickBack()).toBe(true);
  });

  it('warns on unload with an unsaved location change', () => {
    setInitialData();
    render(<ProfileEditPage />);

    const clean = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(clean);
    expect(clean.defaultPrevented).toBe(false);

    fireEvent.change(screen.getByLabelText('Who can see your country'), { target: { value: 'nobody' } });
    const dirty = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(dirty);
    expect(dirty.defaultPrevented).toBe(true);
  });

  it('treats a pending location save as unsaved, and a finished one as saved', async () => {
    setInitialData();
    let finish: (value: unknown) => void = () => undefined;
    mocked.put.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
    render(<ProfileEditPage />);

    fireEvent.change(screen.getByLabelText('Who can see your country'), { target: { value: 'nobody' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save location' }));
    expect(mocked.put).toHaveBeenLastCalledWith('/api/location', { place_id: 1, country_audience: 'nobody', city_audience: 'nobody' });
    expect(clickBack()).toBe(false);

    await act(async () => { finish({ success: true, message: 'Location saved.', data: { place: portland, country_audience: 'nobody', city_audience: 'nobody' } }); });
    await screen.findByText('Location saved.');

    (window.confirm as jest.Mock).mockClear();
    expect(clickBack()).toBe(true);
    expect(window.confirm).not.toHaveBeenCalled();
    expect(screen.getByLabelText<HTMLSelectElement>('Who can see your country').value).toBe('nobody');
    expect(screen.getByLabelText<HTMLSelectElement>('Who can see your city').value).toBe('nobody');
  });

  it('closes the city results with Escape', async () => {
    setInitialData();
    mocked.get.mockImplementation(() => Promise.resolve({ data: [portland] }));
    render(<ProfileEditPage />);

    const search = screen.getByRole('combobox', { name: 'City' });
    fireEvent.change(search, { target: { value: 'port' } });
    await screen.findByRole('option', { name: portland.label }, { timeout: 2000 });

    fireEvent.keyDown(search, { key: 'Escape' });
    expect(screen.queryByRole('listbox', { name: 'Matching cities' })).toBeNull();
  });
});
