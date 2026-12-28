import { finderGroups } from './pages';

const none = { pages: [], admin: [] };

describe('finderGroups', () => {
  it('lists the menus, then the shortcuts, then each admin section', () => {
    const groups = finderGroups(
      {
        pages: [{ label: 'Edit profile', href: '/me/edit', icon: 'circle-user' }],
        admin: [
          { label: null, items: [{ label: 'Work queue', href: '/admin', count: 4 }] },
          { label: 'People', items: [{ label: 'Users', href: '/admin/users', count: null }] },
        ],
      },
      [{ label: 'Messages', href: '/messages', icon: 'mail', badge: 2 }],
      [{ label: 'Settings', href: '/user/settings' }],
    );

    expect(groups.map(({ label, pages }) => [label, ...pages.map((page) => page.label)])).toEqual([
      ['Pages', 'Messages'],
      ['Your account', 'Settings', 'Edit profile'],
      ['Admin', 'Work queue'],
      ['Admin: People', 'Users'],
    ]);
    expect(groups.map(({ pages }) => pages[0]?.count)).toEqual([2, 0, 4, 0]);
  });

  it('lists a page once, and leaves out a group with nothing left in it', () => {
    const profile = { label: 'Profile', href: '/me' };

    expect(finderGroups(none, [profile], [profile])).toEqual([
      { label: 'Pages', pages: [{ label: 'Profile', href: '/me', icon: undefined, count: 0 }] },
    ]);
  });

  it('never offers an address outside the site', () => {
    expect(finderGroups(none, [
      { label: 'Script', href: 'javascript:alert(1)' },
      { label: 'Elsewhere', href: '//example.test/' },
    ], [])).toEqual([]);
  });
});
