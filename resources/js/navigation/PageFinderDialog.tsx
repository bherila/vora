import { Count, Icon, ICON_NAMES, type IconName } from 'bwh-ui';
import { defaultFilter } from 'cmdk';

import { Command, CommandDialog, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command';
import { t } from '@/lib/i18n';
import type { FinderGroup } from '@/navigation/pages';

export interface PageFinderDialogProps {
  groups: FinderGroup[];
  open: boolean;
  onOpenChange: (open: boolean) => void;
  navigate?: (href: string) => void;
}

function isIconName(name: string | undefined): name is IconName {
  return ICON_NAMES.some((known) => known === name);
}

/** "evenements" finds "Événements". */
function plain(text: string): string {
  return text.normalize('NFD').replace(/\p{Diacritic}/gu, '');
}

/** Below this, the letters are only scattered through the name: "audit" in "Duplicate clusters". */
const LEAST_MATCH = 0.02;

/** By the page's name, then its group's. The value is the address, which nobody searches for. */
function match(_href: string, search: string, [label = '', group = '']: string[] = []): number {
  const score = defaultFilter(plain(label), plain(search), [plain(group)]);

  return score < LEAST_MATCH ? 0 : score;
}

/** Loaded the first time it opens: see PageFinder. */
export function PageFinderDialog({ groups, open, onOpenChange, navigate = (href) => window.location.assign(href) }: PageFinderDialogProps) {
  return (
    <CommandDialog
      open={open}
      onOpenChange={onOpenChange}
      title={t('Go to a page')}
      description={t('Type to find a page, then press Enter to open it.')}
    >
      {/* Its vim keys take Ctrl+K, which closes the dialog here. */}
      <Command label={t('Go to a page')} filter={match} loop vimBindings={false}>
        <CommandInput placeholder={t('Go to a page…')} />
        <CommandList label={t('Pages')}>
          <CommandEmpty>{t('No page has that name.')}</CommandEmpty>
          {groups.map((group) => (
            <CommandGroup key={group.label} heading={group.label}>
              {group.pages.map((page) => (
                <CommandItem
                  key={page.href}
                  value={page.href}
                  keywords={[page.label, group.label]}
                  // The site color, as for the current page in the admin sidebar.
                  className="data-[selected=true]:bg-ui-tint data-[selected=true]:text-ui-tint-fg"
                  onSelect={() => {
                    onOpenChange(false);
                    navigate(page.href);
                  }}
                >
                  {isIconName(page.icon) && <Icon name={page.icon} />}
                  <span className="min-w-0 flex-1 truncate">{page.label}</span>
                  <Count value={page.count} />
                </CommandItem>
              ))}
            </CommandGroup>
          ))}
        </CommandList>
      </Command>
    </CommandDialog>
  );
}
