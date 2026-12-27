import { Check } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';

import { FollowSuggestionButton, type SuggestedPerson } from '@/components/app-side-rail';
import { Avatar } from '@/components/avatar';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { safeInternalUrl } from '@/security/dom-url';

import { type OnboardingData, onboardingSteps } from './OnboardingChecklist';
import { PostComposer } from './PostComposer';
import type { CommunityPost } from './types';

const SUGGESTION_LIMIT = 4;

/**
 * Whether the feed should open as the first-run page instead of a timeline:
 * the guide is still active and the account has neither posted nor followed
 * anyone, so there is nothing of its own to show yet.
 *
 * `hasFollowing` is the feed's own answer (any accepted follow, persona
 * audiences included). The checklist's human-only `is_following` step cannot
 * stand in for it: an account that follows only personas already has a
 * Following feed and must not be held on the setup page.
 */
export function isDayOne(onboarding: OnboardingData | null, hasFollowing: boolean): boolean {
  return onboarding !== null
    && !hasFollowing
    && onboarding.steps.has_posted !== true
    && onboarding.steps.is_following !== true;
}

interface SectionProps {
  title: string;
  why: string;
  complete: boolean;
  children?: ReactNode;
}

/** One thing to do, without a frame or a step count: done ones fade and fold. */
function Section({ title, why, complete, children }: SectionProps) {
  return (
    <section aria-label={title} className={`space-y-3 ${complete ? 'opacity-70' : ''}`}>
      <div>
        <h2 className="flex items-center gap-2 text-lg font-semibold">
          {complete && <Check className="h-4 w-4" aria-hidden="true" />}
          {title}
          {complete && <span className="sr-only">{t('(done)')}</span>}
        </h2>
        <p className="text-sm text-muted-foreground">{why}</p>
      </div>
      {!complete && children}
    </section>
  );
}

interface DayOneProps {
  onboarding: OnboardingData;
  /** Leave the first-run page for the ordinary feed. */
  onContinue: () => void;
  onPosted: (post: CommunityPost) => void;
}

/**
 * The first-run feed: what fills it (people to follow) and a place to say
 * hello, each finished in place, instead of an empty timeline. It asks for
 * nothing up front: the name and picture are asked for at the first share.
 */
export function DayOne({ onboarding, onContinue, onPosted }: DayOneProps) {
  const [people, setPeople] = useState<SuggestedPerson[] | null>(null);
  const steps = onboardingSteps(onboarding);
  const firstName = onboarding.display_name.split(' ')[0];
  const ordered = steps.filter((step) => step.key !== 'has_interests');
  const interestsDone = onboarding.steps.has_interests === true;
  const needsFollows = steps.some((step) => step.key === 'is_following' && !step.complete);

  useEffect(() => {
    if (!needsFollows) return;

    let active = true;
    fetchWrapper.get('/api/side-rail')
      .then((response) => {
        if (active) setPeople(((response as { data?: { suggested_people?: SuggestedPerson[] } }).data?.suggested_people ?? []).slice(0, SUGGESTION_LIMIT));
      })
      .catch(() => {
        if (active) setPeople([]);
      });

    return () => {
      active = false;
    };
  }, [needsFollows]);

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-baseline justify-between gap-3">
        <div>
          <h1 className="text-3xl font-bold tracking-tight">{t('Welcome, :first_name', { first_name: firstName })}</h1>
          <p className="mt-1 text-muted-foreground">{t('Your feed shows what the people you follow share.')}</p>
        </div>
        <button type="button" className="text-sm text-muted-foreground underline-offset-4 hover:text-foreground hover:underline" onClick={onContinue}>
          {t('Show the feed')}
        </button>
      </div>

      {onboarding.steps.has_interests !== undefined && (
        <p className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
          {interestsDone ? (
            <>
              <Check className="h-4 w-4 text-foreground" aria-hidden="true" />
              {tx('Interests chosen.<a>Edit</a>', { a: (text) => <a className="underline underline-offset-4 hover:text-foreground" href="/me">{text}</a> })}
            </>
          ) : (
            <>
              {tx('Pick a few interests so suggestions fit you.<a>Choose interests</a>', { a: (text) => <a className="font-medium text-foreground underline underline-offset-4" href="/me">{text}</a> })}
            </>
          )}
        </p>
      )}

      <div className="space-y-8">
        {ordered.map((step) => {
          if (step.key === 'is_following') {
            return (
              <Section key={step.key} title={t('Follow a few people')} why={t('Picked from your interests. Following builds your feed.')} complete={step.complete}>
                {people === null ? (
                  <p className="text-sm text-muted-foreground">{t('Finding people…')}</p>
                ) : (
                  <ul className="space-y-2" aria-label={t('Suggested people')}>
                    {people.map((person) => {
                      const href = safeInternalUrl(person.href);

                      return (
                        <li key={person.id} className="flex items-center gap-3">
                          <Avatar name={person.display_name} src={person.avatar_url} crop={person.avatar_crop} sizeClassName="h-9 w-9" />
                          <span className="min-w-0 flex-1">
                            {href ? <a href={href} className="block truncate text-sm font-medium hover:underline">{person.display_name}</a> : <span className="block truncate text-sm font-medium">{person.display_name}</span>}
                            {person.matching_interests_count > 0 && (
                              <span className="block text-xs text-muted-foreground">
                                {tc(':count shared interest|:count shared interests', person.matching_interests_count)}
                              </span>
                            )}
                          </span>
                          <FollowSuggestionButton person={person} />
                        </li>
                      );
                    })}
                  </ul>
                )}
                {moduleEnabled('galleries') && (
                  <a href="/users" className="text-sm text-muted-foreground underline-offset-4 hover:text-foreground hover:underline">
                    {people !== null && people.length === 0 ? t('Browse people') : t('More people')}
                  </a>
                )}
              </Section>
            );
          }

          return (
            <Section key={step.key} title={t('Say hello')} why={t('Optional. A first post helps people decide to follow back.')} complete={step.complete}>
              <PostComposer onCreated={onPosted} />
            </Section>
          );
        })}
      </div>
    </div>
  );
}
