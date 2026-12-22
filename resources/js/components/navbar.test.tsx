import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import { hydrateIdentityStore } from '@/identity';

import Navbar from './navbar';

jest.mock('@/community/NotificationBell', () => ({ NotificationBell: () => null }));
jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    post: jest.fn(() => Promise.resolve({ data: { active_identity_id: 17 } })),
  },
}));

const accountMenu = {
  label: 'Human Name',
  avatarUrl: null,
  profileHref: '/me',
  items: [
    { type: 'link' as const, label: 'Settings', href: '/settings' },
    { type: 'link' as const, label: 'Invites', href: '/invites' },
    { type: 'action' as const, label: 'Log out', action: 'logout' as const },
  ],
};

function renderNavbar() {
  return render(
    <Navbar
      authenticated
      navItems={[]}
      adminMenu={null}
      accountMenu={accountMenu}
      guestMenuItems={[]}
    />,
  );
}

function hydratePersonas(activeIdentityId: number | null = null): void {
  hydrateIdentityStore([
    { id: null, displayName: 'Human Name', avatarUrl: null },
    { id: 17, displayName: 'Kira', avatarUrl: null },
  ], activeIdentityId);
}

beforeAll(() => {
  Object.defineProperty(window, 'matchMedia', {
    writable: true,
    value: jest.fn().mockReturnValue({
      matches: false,
      addEventListener: jest.fn(),
      removeEventListener: jest.fn(),
    }),
  });
});

beforeEach(() => {
  localStorage.clear();
  jest.clearAllMocks();
  hydrateIdentityStore([], null);
});

describe('Navbar theme controls', () => {
  it('keeps the theme choice reachable from the phone drawer for signed-in users', () => {
    renderNavbar();
    fireEvent.click(screen.getByRole('button', { name: 'Toggle navigation menu' }));

    const appearance = screen.getByRole('group', { name: 'Appearance' });
    fireEvent.click(within(appearance).getByRole('button', { name: 'Dark' }));

    expect(within(appearance).getByRole('button', { name: 'Dark' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByTitle('Dark')).toHaveAttribute('aria-pressed', 'true');
    expect(localStorage.getItem('theme')).toBe('dark');
  });
});

describe('Navbar account and identity menu', () => {
  it('does not render untrusted DOM data as navigation URLs', () => {
    const { container } = render(
      <Navbar
        brand={{ label: 'Unsafe brand', href: 'javascript:alert(1)' }}
        authenticated={false}
        navItems={[{ label: 'Unsafe nav', href: '//evil.example/nav' }]}
        adminMenu={null}
        accountMenu={null}
        guestMenuItems={[{ label: 'Unsafe guest', href: 'data:text/html,<script>alert(1)</script>' }]}
      />,
    );

    expect(container.querySelectorAll('a')).toHaveLength(0);
    expect(screen.queryByRole('link', { name: 'Unsafe brand' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Unsafe nav' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Unsafe guest' })).toBeNull();
    expect(screen.getByText('Unsafe brand').closest('span')).not.toBeNull();
  });

  it('shares grouped admin links between the keyboard menu and a collapsed mobile section', async () => {
    render(<Navbar authenticated navItems={[{ label: 'Events', href: '/events' }]}
      adminMenu={{ label: 'Admin', badge: 0, items: [
        { type: 'link', section: 'People', label: 'Users', href: '/admin/users' },
        { type: 'link', section: 'Moderation', label: 'Abuse reports', href: '/admin/reports' },
      ] }}
      accountMenu={accountMenu} guestMenuItems={[]} />);
    const trigger = screen.getByRole('button', { name: 'Admin' });
    trigger.focus();
    fireEvent.keyDown(trigger, { key: 'ArrowDown' });
    const users = await screen.findByRole('menuitem', { name: 'Users' });
    await waitFor(() => expect(users).toHaveFocus());
    expect(screen.getByText('People')).toBeVisible();
    expect(screen.getByText('Moderation')).toBeVisible();
    fireEvent.keyDown(users, { key: 'ArrowDown' });
    const reports = screen.getByRole('menuitem', { name: 'Abuse reports' });
    await waitFor(() => expect(reports).toHaveFocus());
    fireEvent.keyDown(reports, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    expect(trigger).toHaveFocus();

    fireEvent.click(screen.getByRole('button', { name: 'Toggle navigation menu' }));
    const toggle = screen.getByText('Admin', { selector: 'summary' });
    expect(toggle.parentElement).not.toHaveAttribute('open');
    fireEvent.click(toggle);
    expect(screen.getByRole('link', { name: 'Users' })).toHaveAttribute('href', '/admin/users');
    expect(screen.getByRole('link', { name: 'Abuse reports' })).toHaveAttribute('href', '/admin/reports');
  });

  it('shows the total waiting on the Admin menu, on desktop and in the drawer', () => {
    const items = [{ type: 'link' as const, section: 'People', label: 'Users', href: '/admin/users' }];
    const navbar = (badge: number | null) => <Navbar authenticated navItems={[]} adminMenu={{ label: 'Admin', badge, items }}
      accountMenu={accountMenu} guestMenuItems={[]} />;
    const { container, rerender } = render(navbar(1204));
    fireEvent.click(screen.getByRole('button', { name: 'Toggle navigation menu' }));

    expect(screen.getByRole('button', { name: 'Admin (1,204) waiting for review' })).toBeVisible();
    expect(container.querySelector('summary')).toHaveTextContent('Admin (1,204) waiting for review');

    // Left out when it could not be counted, as when nothing waits.
    rerender(navbar(null));
    expect(screen.getByRole('button', { name: 'Admin' })).toBeVisible();
    expect(container.querySelector('summary')).toHaveTextContent(/^Admin$/);
  });

  it('makes invalid desktop, mobile, admin, and account destinations inert', () => {
    const { container } = render(
      <Navbar
        brand={{ label: 'Unsafe brand', href: 'javascript:alert(1)' }}
        authenticated
        navItems={[{ label: 'Unsafe nav', href: '//evil.example/nav' }]}
        adminMenu={{
          label: 'Admin',
          items: [{ type: 'link', label: 'Unsafe admin', href: 'data:text/html,unsafe' }],
        }}
        accountMenu={{
          label: 'Human Name',
          profileHref: 'javascript:alert(1)',
          items: [
            { type: 'link', label: 'Unsafe account', href: '//evil.example/account' },
            { type: 'action', label: 'Log out', action: 'logout' },
          ],
        }}
        guestMenuItems={[]}
      />,
    );

    const admin = screen.getByRole('button', { name: 'Admin' });
    fireEvent.click(admin);
    expect(screen.getByRole('menuitem', { name: 'Unsafe admin' })).toHaveAttribute('aria-disabled', 'true');
    fireEvent.click(admin);
    fireEvent.click(screen.getByRole('button', { name: 'Toggle navigation menu' }));

    expect(container.querySelectorAll('a')).toHaveLength(0);
    expect(screen.queryByRole('link', { name: 'Unsafe admin' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Unsafe account' })).toBeNull();

    fireEvent.click(screen.getByRole('button', {
      name: 'Account and identity menu (currently Human Name)',
    }));
    const menu = screen.getByRole('menu');
    expect(within(menu).queryByRole('link')).toBeNull();
    expect(within(menu).getByRole('menuitem', { name: 'Profile' })).toHaveAttribute('aria-disabled', 'true');
    expect(within(menu).getByRole('menuitem', { name: 'Unsafe account' })).toHaveAttribute('aria-disabled', 'true');
  });

  it('uses one accessible menu in the persona-free state and keeps every account link available', () => {
    const { container } = renderNavbar();

    expect(screen.getByRole('navigation').className).not.toContain('flex-wrap');
    expect(screen.queryByText(/Creating as/)).toBeNull();

    const trigger = screen.getByRole('button', {
      name: 'Account and identity menu (currently Human Name)',
    });
    expect(trigger).toHaveAttribute('aria-haspopup', 'menu');
    expect(trigger).toHaveAttribute('aria-expanded', 'false');
    expect(trigger).toHaveClass('min-h-6', 'min-w-6');
    expect(container.querySelectorAll('.lucide-chevron-down')).toHaveLength(1);

    fireEvent.click(trigger);

    const menu = screen.getByRole('menu');
    expect(within(menu).queryByText('Acting as')).toBeNull();
    expect(within(menu).getByRole('menuitem', { name: 'Profile' })).toHaveAttribute('href', '/me');
    expect(within(menu).getByRole('menuitem', { name: 'Settings' })).toHaveAttribute('href', '/settings');
    expect(within(menu).getByRole('menuitem', { name: 'Invites' })).toHaveAttribute('href', '/invites');
    expect(within(menu).getByRole('menuitem', { name: 'Log out' })).toBeInTheDocument();
    expect(
      within(menu).getAllByRole('menuitem').every((item) => item.classList.contains('min-h-6')),
    ).toBe(true);
  });

  it('shows avatars without their solid border', () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    const { unmount } = render(
      <Navbar authenticated navItems={[]} adminMenu={null} accountMenu={{ ...accountMenu, avatarUrl: '/me.jpg', avatarCrop: crop }} guestMenuItems={[]} />,
    );
    const trigger = screen.getByRole('button', { name: 'Account and identity menu (currently Human Name)' });
    expect(within(trigger).getByTestId('cropped-image')).toContainElement(within(trigger).getByRole('img', { name: 'Human Name' }));
    unmount();

    // Acting as a persona: its own picture, whole when it has no border.
    hydrateIdentityStore([
      { id: null, displayName: 'Human Name', avatarUrl: '/me.jpg', avatarCrop: crop },
      { id: 17, displayName: 'Kira', avatarUrl: '/kira.jpg', avatarCrop: null },
    ], 17);
    renderNavbar();
    const personaTrigger = screen.getByRole('button', { name: 'Account and identity menu (currently Kira)' });
    expect(within(personaTrigger).queryByTestId('cropped-image')).toBeNull();
    expect(within(personaTrigger).getByRole('img', { name: 'Kira' })).toHaveAttribute('src', '/kira.jpg');

    fireEvent.click(personaTrigger);
    const human = within(screen.getByRole('menu')).getByRole('menuitemradio', { name: /Human Name/ });
    expect(within(human).getByTestId('cropped-image')).toBeInTheDocument();
  });

  it('combines acting-as choices and account links without a second trigger', () => {
    hydratePersonas(17);
    const { container } = renderNavbar();

    const trigger = screen.getByRole('button', {
      name: 'Account and identity menu (currently Kira)',
    });
    expect(trigger.querySelector('[data-identity-label]')).toHaveClass('hidden', 'sm:inline');
    expect(container.querySelectorAll('.lucide-chevron-down')).toHaveLength(1);
    expect(screen.queryByRole('button', { name: 'Account menu' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Switch identity/ })).toBeNull();

    fireEvent.click(trigger);

    const menu = screen.getByRole('menu');
    expect(within(menu).getByText('Acting as')).toBeInTheDocument();
    expect(within(menu).getByRole('menuitemradio', { name: 'Kira' })).toHaveAttribute('aria-checked', 'true');
    expect(within(menu).getByRole('menuitemradio', { name: 'Human Name' })).toHaveAttribute('aria-checked', 'false');
    expect(
      within(menu).getAllByRole('menuitemradio').every((item) => item.classList.contains('min-h-6')),
    ).toBe(true);
    expect(within(menu).getByRole('menuitem', { name: 'Profile' })).toHaveAttribute('href', '/me');
    expect(within(menu).getByText('Switching changes who you create as — never what you can see.')).toBeInTheDocument();
  });

  it('switches authorship through the session endpoint and keeps the Creating-as banner', async () => {
    hydratePersonas();
    renderNavbar();

    fireEvent.click(screen.getByRole('button', {
      name: 'Account and identity menu (currently Human Name)',
    }));
    fireEvent.click(screen.getByRole('menuitemradio', { name: 'Kira' }));

    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/identity', { character_id: 17 }));
    expect(await screen.findByRole('heading', { name: /Creating as Kira\./ })).toBeInTheDocument();
    expect(screen.getByText("New posts, uploads, and stories will be from Kira. What you can see doesn't change.")).toBeInTheDocument();
    expect(screen.queryByRole('menu')).toBeNull();
  });

  it('supports arrow movement and Escape dismissal with focus returned to the trigger', async () => {
    hydratePersonas();
    renderNavbar();

    const trigger = screen.getByRole('button', {
      name: 'Account and identity menu (currently Human Name)',
    });
    trigger.focus();
    fireEvent.keyDown(trigger, { key: 'ArrowDown' });

    const accountIdentity = await screen.findByRole('menuitemradio', { name: 'Human Name' });
    await waitFor(() => expect(accountIdentity).toHaveFocus());

    fireEvent.keyDown(accountIdentity, { key: 'ArrowDown' });
    const personaIdentity = screen.getByRole('menuitemradio', { name: 'Kira' });
    await waitFor(() => expect(personaIdentity).toHaveFocus());

    fireEvent.keyDown(personaIdentity, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    expect(trigger).toHaveFocus();
  });

  it('traps Tab inside the open modal menu instead of exposing the page behind it', async () => {
    hydratePersonas();
    renderNavbar();

    const trigger = screen.getByRole('button', {
      name: 'Account and identity menu (currently Human Name)',
    });
    trigger.focus();
    fireEvent.keyDown(trigger, { key: 'ArrowDown' });

    const firstItem = await screen.findByRole('menuitemradio', { name: 'Human Name' });
    await waitFor(() => expect(firstItem).toHaveFocus());

    expect(fireEvent.keyDown(firstItem, { key: 'Tab' })).toBe(false);
    expect(screen.getByRole('menu')).toBeInTheDocument();
    expect(screen.getByRole('menuitemradio', { name: 'Kira' })).toHaveFocus();
    expect(screen.getByTitle('System')).not.toHaveFocus();
  });
});
