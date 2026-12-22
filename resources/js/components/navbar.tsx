import { ChevronDown, Laptop, Menu, Moon, Sun, X } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, useEffect, useState } from 'react';

import { logoutDestination } from '@/auth/logout';
import { NotificationBell } from '@/community/NotificationBell';
import { Avatar } from '@/components/avatar';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { fetchWrapper } from '@/fetchWrapper';
import { type IdentityOption, switchActiveIdentity, useIdentityStore } from '@/identity';
import type { BorderCrop } from '@/media/CroppedImage';
import { clearLocalUploadCopies } from '@/media/localUploadQueue';
import { safeInternalUrl } from '@/security/dom-url';

type NavbarProps = {
  brand?: NavbarBrand;
  authenticated: boolean;
  navItems: NavLink[];
  adminMenu: NavMenu | null;
  accountMenu: AccountMenu | null;
  guestMenuItems: GuestMenuItem[];
};

type ThemeMode = 'system' | 'dark' | 'light';

const THEME_OPTIONS: { mode: ThemeMode; label: string; Icon: typeof Laptop }[] = [
  { mode: 'system', label: 'System', Icon: Laptop },
  { mode: 'dark', label: 'Dark', Icon: Moon },
  { mode: 'light', label: 'Light', Icon: Sun },
];

export interface NavbarBrand {
  label: string;
  href: string;
}

export interface NavLink {
  label: string;
  href: string;
  badge?: number;
}

export interface GuestMenuItem extends NavLink {
  variant?: 'link' | 'primary';
}

export interface NavMenuLinkItem extends NavLink {
  type: 'link';
}

export interface NavMenuActionItem {
  type: 'action';
  label: string;
  action: 'logout';
}

export type AccountMenuItem = NavMenuLinkItem | NavMenuActionItem;

export interface NavMenu {
  label: string;
  /** Items waiting across the menu's pages; null when they could not be counted. */
  badge?: number | null;
  items: (NavMenuLinkItem & { section?: string })[];
}

export interface AccountMenu {
  label: string;
  avatarUrl?: string | null;
  avatarCrop?: BorderCrop | null;
  /** Profile destination, exposed as an item in the combined account menu. */
  profileHref?: string;
  items: AccountMenuItem[];
}

function applyTheme(mode: ThemeMode) {
  const root = document.documentElement;
  const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
  const isDark = mode === 'dark' || (mode === 'system' && prefersDark);
  root.classList.toggle('dark', isDark);
}

function navLabel(item: NavLink): string {
  return typeof item.badge === 'number' && item.badge > 0 ? `${item.label} (${item.badge})` : item.label;
}

function AdminMenuLabel({ menu }: { menu: NavMenu }) {
  if (!menu.badge) return menu.label;

  return <span>{menu.label} ({menu.badge.toLocaleString()})<span className="sr-only"> waiting for review</span></span>;
}

function adminSections(menu: NavMenu) {
  const groups = new Map<string, NavMenuLinkItem[]>();
  for (const item of menu.items) {
    const section = item.section ?? '';
    const links = groups.get(section) ?? [];
    links.push(item);
    groups.set(section, links);
  }
  return Array.from(groups);
}

const sectionClass = 'px-4 pb-1 pt-2 text-xs font-medium uppercase tracking-wide text-muted-foreground';

interface InternalNavLinkProps {
  href: string;
  className: string;
  invalidClassName?: string;
  onClick?: () => void;
  children: ReactNode;
}

/**
 * Navigation data is hydrated from the DOM. Invalid destinations stay visible
 * as inert text so a bad payload cannot create a focusable, top-jumping "#"
 * fallback that still announces itself as a link.
 */
function InternalNavLink({
  href,
  className,
  invalidClassName = className,
  onClick,
  children,
}: InternalNavLinkProps) {
  const safeHref = safeInternalUrl(href);

  if (safeHref === null) {
    return <span className={invalidClassName}>{children}</span>;
  }

  return <a href={safeHref} className={className} onClick={onClick}>{children}</a>;
}

function MenuLink({ item }: { item: NavMenuLinkItem }) {
  const safeHref = safeInternalUrl(item.href);
  const className = 'min-h-6 rounded-none px-4 py-2';

  if (safeHref === null) {
    return <DropdownMenuItem disabled className={className}>{item.label}</DropdownMenuItem>;
  }

  return (
    <DropdownMenuItem asChild className={className}>
      <a href={safeHref}>{item.label}</a>
    </DropdownMenuItem>
  );
}

function identityValue(identityId: number | null): string {
  return identityId === null ? 'account' : `character:${identityId}`;
}

function combinedAccountItems(accountMenu: AccountMenu | null): AccountMenuItem[] {
  if (!accountMenu) {
    return [];
  }

  const profileAlreadyPresent = accountMenu.items.some(
    (item) => item.type === 'link' && item.href === accountMenu.profileHref,
  );

  if (!accountMenu.profileHref || profileAlreadyPresent) {
    return accountMenu.items;
  }

  return [
    { type: 'link', label: 'Profile', href: accountMenu.profileHref },
    ...accountMenu.items,
  ];
}

function trapMenuTab(event: KeyboardEvent<HTMLDivElement>): void {
  if (event.key !== 'Tab') {
    return;
  }

  event.preventDefault();
  const items = Array.from(
    event.currentTarget.querySelectorAll<HTMLElement>('[role="menuitem"], [role="menuitemradio"]'),
  ).filter((item) => item.getAttribute('aria-disabled') !== 'true');
  const currentIndex = items.indexOf(document.activeElement as HTMLElement);
  const direction = event.shiftKey ? -1 : 1;
  const nextIndex = currentIndex < 0
    ? (event.shiftKey ? items.length - 1 : 0)
    : (currentIndex + direction + items.length) % items.length;

  items[nextIndex]?.focus();
}

export default function Navbar({
  brand = { label: '', href: '/' },
  authenticated,
  navItems,
  adminMenu,
  accountMenu,
  guestMenuItems,
}: NavbarProps) {
  const { identities, activeIdentityId: selectedIdentityId } = useIdentityStore();
  const [userMenuOpen, setUserMenuOpen] = useState(false);
  const [identitySaving, setIdentitySaving] = useState(false);
  const [identityError, setIdentityError] = useState('');
  const sections = adminMenu ? adminSections(adminMenu) : [];
  const [mobileOpen, setMobileOpen] = useState(false);
  const [theme, setTheme] = useState<ThemeMode>(() => (localStorage.getItem('theme') as ThemeMode) || 'system');

  useEffect(() => {
    applyTheme(theme);
    localStorage.setItem('theme', theme);
  }, [theme]);

  useEffect(() => {
    const mq = window.matchMedia('(prefers-color-scheme: dark)');
    const onChange = () => {
      const saved = (localStorage.getItem('theme') as ThemeMode) || 'system';
      if (saved === 'system') applyTheme('system');
    };
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);

  const handleLogout = async () => {
    let destination: string | null = null;
    // Upload originals kept on this device go with the session (shared devices).
    const clearing = clearLocalUploadCopies();
    try {
      destination = logoutDestination(await fetchWrapper.post('/logout', {}));
    } finally {
      await Promise.race([clearing, new Promise((resolve) => setTimeout(resolve, 1_000))]);
      window.location.href = destination ?? '/login';
    }
  };

  const activeIdentity = identities.find((identity) => identity.id === selectedIdentityId) ?? identities[0] ?? null;
  const triggerName = activeIdentity?.displayName ?? accountMenu?.label ?? '';
  const triggerAvatarUrl = activeIdentity?.avatarUrl ?? accountMenu?.avatarUrl;
  const triggerAvatarCrop = activeIdentity?.avatarUrl != null ? activeIdentity.avatarCrop : accountMenu?.avatarCrop;
  const accountItems = combinedAccountItems(accountMenu);

  const handleIdentityChange = async (identity: IdentityOption): Promise<void> => {
    if (identitySaving || identity.id === selectedIdentityId) {
      setUserMenuOpen(false);
      return;
    }

    setIdentitySaving(true);
    setIdentityError('');
    try {
      await switchActiveIdentity(identity.id);
      setUserMenuOpen(false);
    } catch {
      setIdentityError('Could not switch identity. Please try again.');
    } finally {
      setIdentitySaving(false);
    }
  };

  return (
    <>
    <nav className='relative mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-3'>
      {/* Left: Branding + Main nav */}
      <div className='flex min-w-0 items-center gap-3 md:gap-6'>
        {authenticated && (
          <button
            type='button'
            className='md:hidden -ml-1 rounded-md p-1 hover:bg-gray-50 dark:hover:bg-[#1f1f1e]'
            onClick={() => setMobileOpen((v) => !v)}
            aria-expanded={mobileOpen}
            aria-label='Toggle navigation menu'
          >
            {mobileOpen ? <X className='h-5 w-5' /> : <Menu className='h-5 w-5' />}
          </button>
        )}
        <InternalNavLink href={brand.href} className='min-w-0 select-none'>
          <h1 className='truncate text-base font-semibold tracking-tight sm:text-lg'>{brand.label}</h1>
        </InternalNavLink>
        <ul className='hidden md:flex items-center gap-4 text-sm'>
          {navItems.map((item) => (
            <li key={`${item.href}:${item.label}`}>
              <InternalNavLink
                href={item.href}
                className='hover:underline underline-offset-4'
                invalidClassName='text-muted-foreground'
              >
                {navLabel(item)}
              </InternalNavLink>
            </li>
          ))}
          {adminMenu && (
            <li>
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <button type="button" className="flex items-center gap-1 hover:underline underline-offset-4">
                    <AdminMenuLabel menu={adminMenu} /> <ChevronDown aria-hidden="true" className="size-3" />
                  </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" aria-label={adminMenu.label} className="w-56 p-0 py-1">
                  {sections.map(([section, links]) => (
                    <DropdownMenuGroup key={section} className="border-t first:border-t-0">
                      {section && <DropdownMenuLabel className={sectionClass}>{section}</DropdownMenuLabel>}
                      {links.map((item) => <MenuLink key={item.href} item={item} />)}
                    </DropdownMenuGroup>
                  ))}
                </DropdownMenuContent>
              </DropdownMenu>
            </li>
          )}
        </ul>
      </div>

      {/* Right: Auth links + Theme toggle */}
      <div className='flex shrink-0 items-center gap-3'>
        {authenticated && <NotificationBell />}
        {!authenticated ? (
          <div className='flex items-center gap-2 text-sm'>
            {guestMenuItems.map((item) => (
              <InternalNavLink
                key={`${item.href}:${item.label}`}
                href={item.href}
                className={item.variant === 'primary'
                  ? 'rounded-md bg-foreground px-3 py-1.5 text-background hover:opacity-90'
                  : 'hover:underline underline-offset-4'}
                invalidClassName='text-muted-foreground'
              >
                {item.label}
              </InternalNavLink>
            ))}
          </div>
        ) : (
          <DropdownMenu
            open={userMenuOpen}
            onOpenChange={(open) => {
              setUserMenuOpen(open);
              if (open) {
                setIdentityError('');
              }
            }}
            modal
          >
            <DropdownMenuTrigger asChild>
              <button
                type='button'
                className='flex min-h-6 min-w-6 items-center gap-2 rounded-md text-sm hover:underline underline-offset-4 disabled:opacity-60'
                aria-haspopup='menu'
                aria-label={`Account and identity menu (currently ${triggerName})`}
                disabled={identitySaving}
              >
                <Avatar name={triggerName} src={triggerAvatarUrl} crop={triggerAvatarCrop} sizeClassName='h-7 w-7' />
                <span data-identity-label className='hidden max-w-[10rem] truncate sm:inline'>{triggerName}</span>
                <ChevronDown className='h-4 w-4' aria-hidden='true' />
              </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
              align='end'
              className='w-64 p-0'
              aria-label='Account and identity'
              onKeyDown={trapMenuTab}
            >
              {identities.length > 0 && activeIdentity && (
                <>
                  <DropdownMenuRadioGroup value={identityValue(selectedIdentityId)}>
                    <DropdownMenuLabel className='px-4 pb-1 pt-3 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400'>
                      Acting as
                    </DropdownMenuLabel>
                    {identities.map((identity) => (
                      <DropdownMenuRadioItem
                        key={identity.id ?? 'user'}
                        value={identityValue(identity.id)}
                        closeOnClick={false}
                        disabled={identitySaving}
                        className='min-h-6 rounded-none py-2 pl-4 pr-4'
                        onClick={() => void handleIdentityChange(identity)}
                      >
                        <Avatar name={identity.displayName} src={identity.avatarUrl} crop={identity.avatarCrop} sizeClassName='h-7 w-7' />
                        <span className='truncate'>{identity.displayName}</span>
                      </DropdownMenuRadioItem>
                    ))}
                  </DropdownMenuRadioGroup>
                  <p className='border-t border-gray-200 px-4 py-3 text-xs text-gray-600 dark:border-[#3E3E3A] dark:text-[#A1A09A]'>
                    Switching changes who you create as — never what you can see.
                  </p>
                  {identityError && (
                    <p className='px-4 pb-3 text-xs text-red-700 dark:text-red-300'>{identityError}</p>
                  )}
                  <DropdownMenuSeparator className='m-0' />
                </>
              )}
              <DropdownMenuGroup className='py-1'>
                {accountItems.map((item) => (
                  item.type === 'link' ? (
                    <MenuLink
                      key={`${item.href}:${item.label}`}
                      item={item}
                    />
                  ) : (
                    <DropdownMenuItem
                      key={`${item.action}:${item.label}`}
                      className='min-h-6 cursor-pointer rounded-none px-4 py-2'
                      onClick={() => void handleLogout()}
                    >
                      {item.label}
                    </DropdownMenuItem>
                  )
                ))}
              </DropdownMenuGroup>
            </DropdownMenuContent>
          </DropdownMenu>
        )}

        {/* Tri-state theme toggle; signed-in phones get it in the drawer instead. */}
        <div className={`${authenticated ? 'hidden md:inline-flex' : 'inline-flex'} items-center overflow-hidden rounded-md border border-gray-200 dark:border-[#3E3E3A]`}>
          <button
            type='button'
            onClick={() => setTheme('system')}
            className={`px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-[#1f1f1e] ${
              theme === 'system'
                ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50'
                : 'text-gray-500 dark:text-gray-400'
            }`}
            title='System'
            aria-pressed={theme === 'system'}
          >
            <Laptop className='w-4 h-4' />
          </button>
          <button
            type='button'
            onClick={() => setTheme('dark')}
            className={`px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-[#1f1f1e] ${
              theme === 'dark'
                ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50'
                : 'text-gray-500 dark:text-gray-400'
            }`}
            title='Dark'
            aria-pressed={theme === 'dark'}
          >
            <Moon className='w-4 h-4' />
          </button>
          <button
            type='button'
            onClick={() => setTheme('light')}
            className={`px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-[#1f1f1e] ${
              theme === 'light'
                ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50'
                : 'text-gray-500 dark:text-gray-400'
            }`}
            title='Light'
            aria-pressed={theme === 'light'}
          >
            <Sun className='w-4 h-4' />
          </button>
        </div>
      </div>

      {/* Mobile navigation drawer: the desktop nav list is hidden below md, so
          this is the only way authenticated users reach the app sections on a
          phone. */}
      {authenticated && mobileOpen && (
        <div className='absolute left-0 right-0 top-full z-50 max-h-[calc(100dvh-4rem)] overflow-y-auto overscroll-contain border-b border-gray-200 bg-white shadow-lg md:hidden dark:border-[#3E3E3A] dark:bg-[#1a1a19]'>
          <ul className='flex flex-col py-2'>
            {navItems.map((item) => (
              <li key={`m:${item.href}:${item.label}`}>
                <InternalNavLink
                  className='block px-4 py-2.5 text-sm hover:bg-gray-50 dark:hover:bg-[#262625]'
                  href={item.href}
                  onClick={() => setMobileOpen(false)}
                  invalidClassName='block px-4 py-2.5 text-sm text-muted-foreground'
                >
                  {navLabel(item)}
                </InternalNavLink>
              </li>
            ))}
            {adminMenu && (
              <li className='mt-1 border-t border-gray-200 pt-1 dark:border-[#3E3E3A]'>
                <details className="group">
                  <summary className="flex cursor-pointer list-none items-center justify-between px-4 py-2.5 text-sm font-medium">
                    <AdminMenuLabel menu={adminMenu} /> <ChevronDown aria-hidden="true" className="size-4 group-open:rotate-180" />
                  </summary>
                  {sections.map(([section, links]) => (
                    <div key={section} className="bg-muted/40">
                      {section && <p className={sectionClass}>{section}</p>}
                      {links.map((item) => (
                        <InternalNavLink
                          key={item.href}
                          className="block px-4 py-2.5 text-sm hover:bg-accent"
                          href={item.href}
                          onClick={() => setMobileOpen(false)}
                          invalidClassName="block px-4 py-2.5 text-sm text-muted-foreground"
                        >
                          {item.label}
                        </InternalNavLink>
                      ))}
                    </div>
                  ))}
                </details>
              </li>
            )}
            {accountMenu && (
              <li className='mt-1 border-t border-gray-200 pt-1 dark:border-[#3E3E3A]'>
                <p className='px-4 pb-1 pt-2 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400'>{accountMenu.label}</p>
                {accountMenu.items.map((item) => (
                  item.type === 'link' ? (
                    <InternalNavLink
                      key={`m:${item.href}:${item.label}`}
                      className='block px-4 py-2.5 text-sm hover:bg-gray-50 dark:hover:bg-[#262625]'
                      href={item.href}
                      onClick={() => setMobileOpen(false)}
                      invalidClassName='block px-4 py-2.5 text-sm text-muted-foreground'
                    >
                      {item.label}
                    </InternalNavLink>
                  ) : (
                    <button
                      key={`m:${item.action}:${item.label}`}
                      type='button'
                      className='block w-full px-4 py-2.5 text-left text-sm hover:bg-gray-50 dark:hover:bg-[#262625]'
                      onClick={() => void handleLogout()}
                    >
                      {item.label}
                    </button>
                  )
                ))}
              </li>
            )}
            <li className='mt-1 border-t border-gray-200 px-4 pb-1 pt-3 dark:border-[#3E3E3A]'>
              <p id='mobile-theme-label' className='pb-2 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400'>Appearance</p>
              <div role='group' aria-labelledby='mobile-theme-label' className='grid grid-cols-3 overflow-hidden rounded-md border border-gray-200 text-sm dark:border-[#3E3E3A]'>
                {THEME_OPTIONS.map(({ mode, label, Icon }) => (
                  <button
                    key={mode}
                    type='button'
                    onClick={() => setTheme(mode)}
                    aria-pressed={theme === mode}
                    className={`flex items-center justify-center gap-1.5 px-2 py-2 ${
                      theme === mode
                        ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50'
                        : 'text-gray-600 hover:bg-gray-50 dark:text-gray-400 dark:hover:bg-[#1f1f1e]'
                    }`}
                  >
                    <Icon className='h-4 w-4' aria-hidden='true' />
                    {label}
                  </button>
                ))}
              </div>
            </li>
          </ul>
        </div>
      )}
    </nav>
    {activeIdentity !== null && activeIdentity.id !== null && (
      <h2 className='bg-blue-50 px-4 py-2 text-center text-sm font-normal text-blue-950 dark:bg-blue-950/40 dark:text-blue-100'>
        <strong>Creating as {activeIdentity.displayName}.</strong>{' '}
        New posts, uploads, and stories will be from {activeIdentity.displayName}. What you can see doesn't change.
      </h2>
    )}
    </>
  );
}
