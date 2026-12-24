import { type ReactNode, useCallback, useEffect, useState } from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';
import { PROFILE_SETUP_INTRO, type ProfileSetupData, ProfileSetupStep } from '@/media/ProfileSetupStep';

interface ProfileSetupInitialData {
  profileSetupNeeded?: boolean;
}

// Saving covers every place on the page; skipping lasts until the next page
// load, which asks again. Neither is stored here beyond this page.
let savedThisPage = false;
let skippedThisPage = false;

/** Whether the next share on this page should show the profile step first. */
export function profileSetupPending(): boolean {
  return readInitialData<ProfileSetupInitialData>().profileSetupNeeded === true && !savedThisPage && !skippedThisPage;
}

/** Test helper: forget this page's save or skip. */
export function resetProfileSetupGate(): void {
  savedThisPage = false;
  skippedThisPage = false;
}

type GatedAction = () => void | Promise<void>;

interface ProfileSetupGate {
  /** Runs the action, first showing the profile step if the account has not saved it. */
  gate: (action: GatedAction) => void;
  /** Render this once in the component that calls gate. */
  dialog: ReactNode;
}

/**
 * The profile step before a first post, comment or follow request: the same
 * step /upload shows, in a dialog. Saving or skipping goes on with the action;
 * closing the dialog cancels it and keeps what the person wrote.
 */
export function useProfileSetupGate(continueLabel: string): ProfileSetupGate {
  const [pending, setPending] = useState<GatedAction | null>(null);

  const gate = useCallback((action: GatedAction): void => {
    if (!profileSetupPending()) {
      void action();
      return;
    }
    setPending(() => action);
  }, []);

  const finish = useCallback((outcome: 'saved' | 'skipped'): void => {
    if (outcome === 'saved') savedThisPage = true;
    else skippedThisPage = true;
    const action = pending;
    setPending(null);
    if (action) void action();
  }, [pending]);

  const dialog = (
    <ProfileSetupDialog
      open={pending !== null}
      continueLabel={continueLabel}
      onSaved={() => finish('saved')}
      onSkipped={() => finish('skipped')}
      onCancel={() => setPending(null)}
    />
  );

  return { gate, dialog };
}

interface ProfileSetupDialogProps {
  open: boolean;
  continueLabel: string;
  onSaved: () => void;
  onSkipped: () => void;
  onCancel: () => void;
}

function ProfileSetupDialog({ open, continueLabel, onSaved, onSkipped, onCancel }: ProfileSetupDialogProps) {
  const [setup, setSetup] = useState<ProfileSetupData | null>(null);

  useEffect(() => {
    if (!open) {
      setSetup(null);
      return;
    }
    let active = true;
    fetchWrapper.get('/api/account/profile-setup')
      .then((response) => {
        if (!active) return;
        const data = (response as { data: ProfileSetupData | null }).data;
        // Saved elsewhere since this page loaded: nothing to ask.
        if (data === null) onSaved();
        else setSetup(data);
      })
      .catch(() => {
        // The step is a nudge, never a wall: go on as a skip would.
        if (active) onSkipped();
      });
    return () => { active = false; };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- fetch once per opening; the callbacks change every render
  }, [open]);

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next) onCancel(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('How people will see you')}</DialogTitle>
          <DialogDescription>{PROFILE_SETUP_INTRO}</DialogDescription>
        </DialogHeader>
        {setup ? (
          <ProfileSetupStep setup={setup} variant="dialog" continueLabel={continueLabel} onDone={onSaved} onSkip={onSkipped} />
        ) : (
          <div className="space-y-3" aria-busy="true" aria-label={t('Loading your profile')}>
            <Skeleton className="h-16 w-16 rounded-full" />
            <Skeleton className="h-9 w-full" />
            <Skeleton className="h-9 w-full" />
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
