import { Clock3, UserRoundPlus, X } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';

import { Avatar } from '@/components/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import type { BorderCrop } from '@/media/CroppedImage';
import { safeInternalUrl } from '@/security/dom-url';
import { useProfileSetupGate } from '@/user/profile-setup-gate';

interface PendingAction {
  label: string;
  count: number;
  href: string;
}

export interface SuggestedPerson {
  id: number;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  href: string;
  interest_match_score: number;
  matching_interests_count: number;
}

interface RecentProfile {
  type: 'user' | 'character';
  id: number;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  href: string;
}

interface SideRailPayload {
  pending_actions: PendingAction[];
  suggested_people: SuggestedPerson[];
  recently_visited: RecentProfile[];
}

interface SideRailResponse {
  data?: Partial<SideRailPayload>;
}

function PersonLink({
  name,
  avatarUrl,
  avatarCrop,
  href,
  detail,
}: {
  name: string;
  avatarUrl: string | null;
  avatarCrop?: BorderCrop | null | undefined;
  href: string;
  detail?: string | undefined;
}) {
  const safeHref = safeInternalUrl(href);
  const content = (
    <>
      <Avatar name={name} src={avatarUrl} crop={avatarCrop} sizeClassName="h-8 w-8" />
      <span className="min-w-0">
        <span className="block truncate text-sm font-medium">{name}</span>
        {detail && <span className="block text-xs text-muted-foreground">{detail}</span>}
      </span>
    </>
  );

  if (safeHref === null) {
    return <div className="flex min-w-0 items-center gap-2 rounded-md p-1.5">{content}</div>;
  }

  return (
    <a href={safeHref} className="flex min-w-0 items-center gap-2 rounded-md p-1.5 hover:bg-muted">
      {content}
    </a>
  );
}

interface FollowSuggestionButtonProps {
  person: SuggestedPerson;
}

export function FollowSuggestionButton({ person }: FollowSuggestionButtonProps) {
  const [state, setState] = useState<'idle' | 'busy' | 'requested'>('idle');
  const [error, setError] = useState('');
  const { gate, dialog: profileSetupDialog } = useProfileSetupGate(t('Send follow request'));
  const followingOn = moduleEnabled('following');

  const follow = async (): Promise<void> => {
    setState('busy');
    setError('');
    try {
      await fetchWrapper.post(`/api/users/${person.id}/follow-requests`, {});
      setState('requested');
    } catch (err) {
      setState('idle');
      setError(typeof err === 'string' ? err : t('Could not send the follow request.'));
    }
  };

  if (!followingOn) return null;

  return (
    <div className="flex shrink-0 flex-col items-end">
      <Button
        type="button"
        size="sm"
        variant="outline"
        disabled={state !== 'idle'}
        aria-label={state === 'requested' ? t('Follow request sent to :name', { name: person.display_name }) : t('Follow :name', { name: person.display_name })}
        onClick={() => gate(follow)}
      >
        {state === 'requested' ? t('Requested') : t('Follow')}
      </Button>
      {error && <span role="alert" className="mt-1 max-w-32 text-right text-xs text-destructive">{error}</span>}
      {profileSetupDialog}
    </div>
  );
}

/**
 * Context for the page beside it. A card renders only when it has something to
 * say: pending actions with nothing waiting are left out instead of listed at
 * zero. Choosing who you create as lives in the navbar and the post composer.
 */
interface AppSideRailProps {
  /** Offer people to follow. Off where suggestions would repeat or distract, such as your own profile. */
  suggestions?: boolean;
}

export function AppSideRail({ suggestions = true }: AppSideRailProps) {
  const [payload, setPayload] = useState<SideRailPayload | null>(null);

  useEffect(() => {
    let active = true;
    fetchWrapper
      .get('/api/side-rail')
      .then((response) => {
        if (!active) return;
        const data = (response as SideRailResponse).data;
        setPayload({
          pending_actions: data?.pending_actions ?? [],
          suggested_people: data?.suggested_people ?? [],
          recently_visited: data?.recently_visited ?? [],
        });
      })
      .catch(() => {
        if (active) setPayload(null);
      });

    return () => {
      active = false;
    };
  }, []);

  const clearHistory = async (): Promise<void> => {
    await fetchWrapper.delete('/api/side-rail/history');
    setPayload((current) => (current ? { ...current, recently_visited: [] } : current));
  };

  const waiting = (payload?.pending_actions ?? []).filter((action) => action.count > 0);
  const waitingTotal = waiting.reduce((sum, action) => sum + action.count, 0);

  return (
    <aside aria-label={t('Account overview')} className="space-y-4">
      {waiting.length > 0 && (
        <Card>
          <CardHeader className="pb-2">
            <CardTitle className="flex items-center gap-2 text-sm">
              {t('Needs you')} <Badge>{waitingTotal}</Badge>
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-1">
            {waiting.map((action) => {
              const safeHref = safeInternalUrl(action.href);
              const content = (
                <>
                  <span>{action.label}</span>
                  <span className="font-semibold tabular-nums">{action.count}</span>
                </>
              );
              const className = 'flex items-center justify-between rounded-md px-1 py-1.5 text-sm';

              return safeHref === null ? (
                <div key={action.label} className={className}>{content}</div>
              ) : (
                <a key={action.label} href={safeHref} className={`${className} hover:bg-muted`}>
                  {content}
                </a>
              );
            })}
          </CardContent>
        </Card>
      )}

      {suggestions && (payload?.suggested_people.length ?? 0) > 0 && (
        <Card>
          <CardHeader className="pb-2">
            <CardTitle className="flex items-center gap-1.5 text-sm">
              <UserRoundPlus className="h-4 w-4" aria-hidden="true" />
              {t('People to discover')}
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-1">
            {payload?.suggested_people.map((person) => (
              <div key={person.id} className="flex items-center justify-between gap-2">
                <PersonLink
                  name={person.display_name}
                  avatarUrl={person.avatar_url}
                  avatarCrop={person.avatar_crop}
                  href={person.href}
                  detail={
                    person.matching_interests_count > 0
                      ? tc(':count shared interest|:count shared interests', person.matching_interests_count)
                      : undefined
                  }
                />
                <FollowSuggestionButton person={person} />
              </div>
            ))}
          </CardContent>
        </Card>
      )}

      {(payload?.recently_visited.length ?? 0) > 0 && (
        <Card>
          <CardHeader className="flex-row items-center justify-between space-y-0 pb-2">
            <CardTitle className="flex items-center gap-1.5 text-sm">
              <Clock3 className="h-4 w-4" aria-hidden="true" />
              {t('Recently visited')}
            </CardTitle>
            <Button type="button" size="sm" variant="ghost" onClick={() => void clearHistory()}>
              {t('Clear')}
            </Button>
          </CardHeader>
          <CardContent className="space-y-1">
            {payload?.recently_visited.map((profile) => (
              <PersonLink
                key={`${profile.type}-${profile.id}`}
                name={profile.display_name}
                avatarUrl={profile.avatar_url}
                avatarCrop={profile.avatar_crop}
                href={profile.href}
              />
            ))}
          </CardContent>
        </Card>
      )}
    </aside>
  );
}

const PEOPLE_STRIP_DISMISSED_KEY = 'vora:people-strip:dismissed';

function readStripDismissed(): boolean {
  try {
    return window.sessionStorage.getItem(PEOPLE_STRIP_DISMISSED_KEY) === '1';
  } catch {
    return false;
  }
}

/**
 * The rail's "People to discover" card as one slim row, for full-width
 * browsing pages that leave the side rail out. Hidden for the rest of the
 * session once dismissed, and absent when there is nobody to suggest.
 */
export function SuggestedPeopleStrip() {
  const [people, setPeople] = useState<SuggestedPerson[]>([]);
  const [dismissed, setDismissed] = useState(readStripDismissed);

  useEffect(() => {
    if (dismissed) return undefined;
    let active = true;
    fetchWrapper
      .get('/api/side-rail')
      .then((response) => {
        if (active) setPeople((response as SideRailResponse).data?.suggested_people ?? []);
      })
      .catch(() => {
        if (active) setPeople([]);
      });

    return () => {
      active = false;
    };
  }, [dismissed]);

  const dismiss = (): void => {
    try {
      window.sessionStorage.setItem(PEOPLE_STRIP_DISMISSED_KEY, '1');
    } catch {
      // Still hide it for this page view.
    }
    setDismissed(true);
  };

  if (dismissed || people.length === 0) return null;

  return (
    <section aria-labelledby="people-strip-heading" className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border border-border bg-card px-3 py-2">
      <h2 id="people-strip-heading" className="order-1 flex shrink-0 items-center gap-1.5 text-sm font-medium">
        <UserRoundPlus className="h-4 w-4" aria-hidden="true" />
        {t('People to discover')}
      </h2>
      {/* Phones: heading and dismiss share the first line; the list scrolls below. */}
      <ul className="order-3 flex w-full min-w-0 gap-4 overflow-x-auto sm:order-2 sm:w-auto sm:flex-1">
        {people.map((person) => (
          <li key={person.id} className="flex shrink-0 items-center gap-1">
            <PersonLink
              name={person.display_name}
              avatarUrl={person.avatar_url}
              avatarCrop={person.avatar_crop}
              href={person.href}
              detail={
                person.matching_interests_count > 0
                  ? tc(':count shared interest|:count shared interests', person.matching_interests_count)
                  : undefined
              }
            />
            <FollowSuggestionButton person={person} />
          </li>
        ))}
      </ul>
      <Button type="button" size="sm" variant="ghost" aria-label={t('Hide people to discover')} onClick={dismiss} className="order-2 ml-auto sm:order-3">
        <X className="h-4 w-4" aria-hidden="true" />
      </Button>
    </section>
  );
}

export function SideRailLayout({
  children,
  enabled = true,
  suggestions = true,
}: {
  children: ReactNode;
  enabled?: boolean;
  suggestions?: boolean;
}) {
  if (!enabled) return <>{children}</>;

  return (
    <div className="grid gap-8 lg:grid-cols-[minmax(0,1fr)_18rem] lg:items-start">
      <div className="min-w-0">{children}</div>
      <AppSideRail suggestions={suggestions} />
    </div>
  );
}
