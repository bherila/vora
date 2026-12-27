import { Check, X } from 'lucide-react';
import { useId, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';
import { txc } from '@/lib/i18n-rich';

import { communityApi } from './api';

export interface OnboardingSteps {
  has_interests: boolean;
  is_following: boolean;
  has_posted: boolean;
}

export interface OnboardingData {
  display_name: string;
  has_personas: boolean;
  /** Steps for modules this instance has turned off are omitted by the server. */
  steps: Partial<OnboardingSteps>;
}

interface StepDef {
  key: keyof OnboardingSteps;
  label: string;
  /** The label inside "Next: …." */
  mid: string;
  why: string;
  href?: string;
  cta: string;
  /** Compact label for the strip's single next-step action. */
  next: string;
}

const STEPS: StepDef[] = [
  {
    key: 'has_interests',
    label: t('Choose your interests'),
    mid: t('choose your interests'),
    why: t('Share what you enjoy and discover common ground.'),
    href: '/me',
    cta: t('Choose your interests'),
    next: t('Pick interests'),
  },
  {
    key: 'is_following',
    label: t('Follow a few people'),
    mid: t('follow a few people'),
    why: t('Build a focused Following feed.'),
    href: '/users',
    cta: t('Browse people'),
    next: t('Find people'),
  },
  {
    key: 'has_posted',
    label: t('Share your first post'),
    mid: t('share your first post'),
    why: t('Introduce yourself or share what is on your mind.'),
    cta: t('Write your first post'),
    next: t('Write a post'),
  },
];

export function focusComposer(): void {
  const composer = document.getElementById('post-composer-body');
  if (!(composer instanceof HTMLElement)) return;

  composer.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
  composer.focus();
}

/** The steps this instance offers, in order, with their completion state. */
export function onboardingSteps(onboarding: OnboardingData): Array<StepDef & { complete: boolean }> {
  return STEPS
    .filter((step) => onboarding.steps[step.key] !== undefined)
    .map((step) => ({ ...step, complete: onboarding.steps[step.key] === true }));
}

interface StepActionProps {
  step: StepDef;
  className: string;
  children: string;
}

function StepAction({ step, className, children }: StepActionProps) {
  return step.href
    ? <a className={className} href={step.href}>{children}</a>
    : <button type="button" className={className} onClick={focusComposer}>{children}</button>;
}

interface OnboardingChecklistProps {
  onboarding: OnboardingData;
}

/**
 * First-run guide shown at the top of the feed while required setup remains.
 * It rests as one strip — progress and the single next step — and expands to
 * the full list on request. Dismissal is persisted on the account so the guide
 * stays gone across devices.
 */
export function OnboardingChecklist({ onboarding }: OnboardingChecklistProps) {
  const [dismissed, setDismissed] = useState(false);
  const [dismissing, setDismissing] = useState(false);
  const [dismissError, setDismissError] = useState('');
  const [expanded, setExpanded] = useState(false);
  const listId = useId();
  const { display_name: displayName, has_personas: hasPersonas } = onboarding;

  if (dismissed) return null;

  const dismiss = async (): Promise<void> => {
    setDismissing(true);
    setDismissError('');

    try {
      await communityApi.dismissOnboarding();
      setDismissed(true);
    } catch {
      setDismissError(t('Could not dismiss the guide. Please try again.'));
      setDismissing(false);
    }
  };

  const steps = onboardingSteps(onboarding);
  const done = steps.filter((step) => step.complete).length;
  const nextStep = steps.find((step) => !step.complete) ?? null;
  // Finishing the last step in this session completes the guide, as the server
  // will report on the next load.
  if (nextStep === null) return null;

  return (
    <section aria-labelledby={`${listId}-heading`} className="rounded-xl border bg-card p-3 text-card-foreground sm:px-4">
      <h2 id={`${listId}-heading`} className="sr-only">{t('Welcome to Vora, :name!', { name: displayName })}</h2>
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <div className="flex gap-1" aria-hidden="true">
          {steps.map((step) => (
            <span key={step.key} className={`h-1 w-6 rounded-full ${step.complete ? 'bg-primary' : 'bg-muted'}`} />
          ))}
        </div>
        <p className="min-w-48 flex-1 text-sm text-muted-foreground">
          {txc('<span>:done of :count done.</span> Next: :step.', steps.length, { span: (text) => <span className="font-semibold text-foreground">{text}</span>, done, step: nextStep.mid })}
        </p>
        <div className="flex items-center gap-1">
          <StepAction step={nextStep} className="inline-flex h-8 items-center rounded-md bg-primary px-3 text-sm font-medium text-primary-foreground hover:bg-primary/90">
            {nextStep.next}
          </StepAction>
          <Button
            type="button"
            size="sm"
            variant="ghost"
            aria-expanded={expanded}
            aria-controls={listId}
            onClick={() => setExpanded((value) => !value)}
          >
            {expanded ? t('Hide steps') : t('See all')}
          </Button>
          <Button
            type="button"
            size="icon-sm"
            variant="ghost"
            onClick={() => void dismiss()}
            aria-label={t('Dismiss checklist')}
            disabled={dismissing}
          >
            <X className="h-4 w-4" />
          </Button>
        </div>
      </div>

      {expanded && (
        <div id={listId} className="mt-4 space-y-4 border-t pt-4">
          <ul className="space-y-3" aria-label={t('Getting started steps')}>
            {steps.map((step) => (
              <li key={step.key} className="flex items-start justify-between gap-3">
                <span className="flex min-w-0 items-start gap-2 text-sm">
                  <span
                    aria-hidden="true"
                    className={`mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full border ${
                      step.complete ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/40'
                    }`}
                  >
                    {step.complete && <Check className="h-3 w-3" />}
                  </span>
                  <span>
                    <span className={step.complete ? 'text-muted-foreground line-through' : 'font-medium'}>
                      {step.label}
                    </span>
                    <span className="sr-only">{step.complete ? t('Completed') : t('Not completed')}</span>
                    <span className="block text-muted-foreground">{step.why}</span>
                  </span>
                </span>
                {!step.complete && (
                  <StepAction step={step} className="shrink-0 text-sm font-medium underline underline-offset-4">
                    {step.cta}
                  </StepAction>
                )}
              </li>
            ))}
          </ul>

          {!hasPersonas && moduleEnabled('personas') && (
            <div className="space-y-2 rounded-md border border-dashed p-3" data-testid="persona-invitation">
              <div className="flex items-center gap-2">
                <span className="text-sm font-medium">{t('Curious about personas?')}</span>
                <Badge variant="outline">{t('Optional')}</Badge>
              </div>
              <p className="text-sm text-muted-foreground">
                {t('A persona is a separate identity for fiction, art, or role-play. Most people never need one.')}
              </p>
              <a className="text-sm font-medium underline underline-offset-4" href="/personas/new">
                {t('Create a persona')}
              </a>
            </div>
          )}
        </div>
      )}

      {dismissError && <p className="mt-2 text-sm text-destructive" role="alert">{dismissError}</p>}
    </section>
  );
}
