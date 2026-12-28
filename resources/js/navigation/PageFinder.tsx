import { Search } from 'lucide-react';
import { type ComponentType, useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';

import { t } from '@/lib/i18n';
import type { PageFinderDialogProps } from '@/navigation/PageFinderDialog';
import type { FinderGroup } from '@/navigation/pages';

interface PageFinderProps {
  groups: FinderGroup[];
}

const loadDialog = () => import('@/navigation/PageFinderDialog').then(({ PageFinderDialog }) => PageFinderDialog);

/** Command on Apple devices, where Control+K deletes to the end of the line in a text field. */
function usesCommandKey(): boolean {
  return /Mac|iPhone|iPad/.test(navigator.platform);
}

/** Another dialog has the keyboard, and may hold work that leaving the page would lose. */
function anotherDialogIsOpen(): boolean {
  return document.querySelector('[data-slot="dialog-content"], [data-slot="alert-dialog-content"], [aria-modal="true"], dialog[open]') !== null;
}

/**
 * The button in the header, and Cmd+K or Ctrl+K anywhere: a dialog that finds a
 * page by name. The dialog is its own script, so a page loads without it.
 */
export function PageFinder({ groups }: PageFinderProps) {
  const [Dialog, setDialog] = useState<ComponentType<PageFinderDialogProps> | null>(null);
  const [open, setOpen] = useState(false);
  const commandKey = usesCommandKey();

  const show = useCallback(() => {
    setOpen(true);
    loadDialog().then((loaded) => setDialog(() => loaded)).catch(() => {
      setOpen(false);
      toast.error(t('The list of pages could not be loaded. Reload the page to try again.'));
    });
  }, []);

  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      // Ready by the time K follows, so the first letters typed are not lost.
      if (event.key === (commandKey ? 'Meta' : 'Control')) void loadDialog().catch(() => undefined);
      const shortcut = event.key.toLowerCase() === 'k' && !event.altKey && !event.shiftKey
        && event.metaKey === commandKey && event.ctrlKey === !commandKey;
      if (!shortcut || event.repeat || event.defaultPrevented) return;
      if (open) {
        event.preventDefault();
        setOpen(false);
      } else if (!anotherDialogIsOpen()) {
        event.preventDefault();
        show();
      }
    };
    document.addEventListener('keydown', onKeyDown);
    return () => document.removeEventListener('keydown', onKeyDown);
  }, [commandKey, open, show]);

  return (
    <>
      <button
        type="button"
        onClick={show}
        onPointerEnter={() => void loadDialog().catch(() => undefined)}
        aria-label={t('Go to a page')}
        aria-haspopup="dialog"
        aria-keyshortcuts={commandKey ? 'Meta+K' : 'Control+K'}
        title={t('Go to a page')}
        className="flex min-h-8 min-w-6 items-center gap-2 rounded-md border-gray-200 text-gray-600 hover:bg-gray-50 lg:border lg:px-2 dark:border-[#3E3E3A] dark:text-gray-300 dark:hover:bg-[#1f1f1e]"
      >
        <Search className="size-5 lg:size-4" aria-hidden="true" />
        <kbd className="hidden font-sans text-xs lg:inline" aria-hidden="true">{commandKey ? '⌘K' : 'Ctrl K'}</kbd>
      </button>
      {Dialog && <Dialog groups={groups} open={open} onOpenChange={setOpen} />}
    </>
  );
}
