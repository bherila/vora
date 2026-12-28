import { t } from '@/lib/i18n';
import { safeInternalUrl } from '@/security/dom-url';

interface FinderItem {
  label: string;
  href: string;
  /** A name from bwh-ui's set. */
  icon?: string;
  /** Waiting for this person: `badge` in the site's menus, `count` in the admin sidebar. */
  badge?: number | null;
  count?: number | null;
}

/** What App\Services\Navigation\PageFinder adds to the navbar's own links. */
export interface FinderData {
  pages: FinderItem[];
  /** The admin sidebar's sections; none for a member. */
  admin: { label: string | null; items: FinderItem[] }[];
}

export interface FinderPage {
  label: string;
  href: string;
  icon: string | undefined;
  count: number;
}

export interface FinderGroup {
  label: string;
  pages: FinderPage[];
}

/** Every page to offer, grouped. A page in two menus is listed once, where it comes first. */
export function finderGroups(finder: FinderData, navItems: FinderItem[], accountItems: FinderItem[]): FinderGroup[] {
  const seen = new Set<string>();

  return [
    { label: t('Pages'), items: navItems },
    { label: t('Your account'), items: [...accountItems, ...finder.pages] },
    ...finder.admin.map(({ label, items }) => ({ label: label === null ? t('Admin') : t('Admin: :section', { section: label }), items })),
  ].map(({ label, items }) => ({
    label,
    pages: items.flatMap((item) => {
      const href = safeInternalUrl(item.href);
      if (href === null || seen.has(href)) return [];
      seen.add(href);

      return [{ label: item.label, href, icon: item.icon, count: item.badge ?? item.count ?? 0 }];
    }),
  })).filter(({ pages }) => pages.length > 0);
}
