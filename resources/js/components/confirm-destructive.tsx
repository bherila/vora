import type { ReactNode } from 'react';

import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

interface ConfirmDestructiveProps {
  open: boolean;
  title: ReactNode;
  /** What happens, in the words the person needs to decide. */
  description: ReactNode;
  confirmLabel: string;
  /** While the action runs: both buttons are disabled and the dialog stays open. */
  busy?: boolean | undefined;
  /** Blocks confirming, for example until a typed confirmation matches. */
  confirmDisabled?: boolean | undefined;
  /** Extra fields shown between the description and the buttons. */
  children?: ReactNode;
  /** A `data-test` hook on the confirm button, for browser journeys. */
  confirmTestId?: string | undefined;
  onConfirm: () => void;
  onCancel: () => void;
}

/**
 * The one way admin pages ask before an action that removes or cannot be
 * undone. Cancel, Escape and the backdrop leave everything as it was.
 */
export function ConfirmDestructive({ open, title, description, confirmLabel, busy = false, confirmDisabled = false, children, confirmTestId, onConfirm, onCancel }: ConfirmDestructiveProps) {
  return (
    <AlertDialog open={open} onOpenChange={(next) => { if (!next && !busy) onCancel(); }}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{title}</AlertDialogTitle>
          <AlertDialogDescription>{description}</AlertDialogDescription>
        </AlertDialogHeader>
        {children}
        <AlertDialogFooter>
          <AlertDialogCancel disabled={busy}>{t('Cancel')}</AlertDialogCancel>
          <Button type="button" variant="destructive" disabled={busy || confirmDisabled} onClick={onConfirm} data-test={confirmTestId}>
            {confirmLabel}
          </Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}
