import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { Avatar } from '@/components/avatar';
import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { t, tc } from '@/lib/i18n';
import type { BorderCrop } from '@/media/CroppedImage';
import { safeInternalUrl } from '@/security/dom-url';
import { type ProfileViewAs, ViewAsBanner } from '@/user/view-as-control';

interface FollowerIdentity {
  id: number;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  restricted: boolean;
}

export interface PersonaFollower {
  follower: FollowerIdentity;
  followed_at: string | null;
}

interface PersonaFollowersMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  has_more: boolean;
}

/** One page of GET /api/characters/{id}/followers; the page hydrates page 1. */
export interface PersonaFollowersData {
  count: number;
  viewer_is_following: boolean;
  followers: PersonaFollower[];
  meta: PersonaFollowersMeta;
}

/** The owner-free persona card (CharacterPresenter::publicCard). */
interface PersonaCard {
  id: number;
  ulid: string;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
}

interface PersonaFollowersViewProps {
  persona: PersonaCard;
  initial: PersonaFollowersData;
  viewAs?: ProfileViewAs | null;
}

interface FollowerRowProps {
  entry: PersonaFollower;
}

function FollowerRow({ entry }: FollowerRowProps) {
  const { follower } = entry;
  return (
    <li className="flex items-center gap-3 rounded-lg border p-3">
      <Avatar name={follower.display_name} src={follower.avatar_url} crop={follower.avatar_crop} sizeClassName="h-10 w-10" />
      <div className="min-w-0">
        <a className="block truncate text-sm font-medium underline underline-offset-4" href={safeInternalUrl(`/users/${follower.id}`) ?? '#'}>
          {follower.display_name}
        </a>
        <p className="text-xs text-muted-foreground">
          {follower.restricted ? t('Follower · Private profile') : t('Follower')}
        </p>
      </div>
    </li>
  );
}

/**
 * A persona's followers (/c/{ulid}/followers). The server applies the same
 * visibility rule and rows as the followers API, so this page only renders
 * what that endpoint returns: account identities that chose to follow, never
 * the human behind the persona. Browsing width, like the persona profile and
 * People, so the rows can form a grid as the list grows.
 */
export function PersonaFollowersView({ persona, initial, viewAs = null }: PersonaFollowersViewProps) {
  const [followers, setFollowers] = useState<PersonaFollower[]>(initial.followers);
  const [meta, setMeta] = useState<PersonaFollowersMeta>(initial.meta);
  const [loadingMore, setLoadingMore] = useState(false);
  const viewAsQuery = viewAs ? `view_as=${viewAs.mode}` : '';
  const profileHref = safeInternalUrl(`/c/${encodeURIComponent(persona.ulid)}${viewAsQuery ? `?${viewAsQuery}` : ''}`) ?? '/explore';
  const count = initial.count;

  const loadMore = async (): Promise<void> => {
    setLoadingMore(true);
    try {
      const query = [`page=${meta.current_page + 1}`, viewAsQuery].filter(Boolean).join('&');
      const response = await fetchWrapper.get(`/api/characters/${persona.id}/followers?${query}`) as { data: PersonaFollowersData };
      setFollowers((current) => {
        const seen = new Set(current.map((entry) => entry.follower.id));
        return [...current, ...response.data.followers.filter((entry) => !seen.has(entry.follower.id))];
      });
      setMeta(response.data.meta);
    } catch (error) {
      toast.error(typeof error === 'string' ? error : t('Could not load more followers.'));
    } finally {
      setLoadingMore(false);
    }
  };

  return (
    <main className={`${BROWSING_PAGE_WIDTH} space-y-6 px-4 py-8`}>
      {viewAs && <ViewAsBanner viewAs={viewAs} />}
      <a className="text-sm underline underline-offset-4" href={profileHref}>
        {t('← Back to :name', { name: persona.display_name })}
      </a>
      <header className="flex items-center gap-4">
        <Avatar name={persona.display_name} src={persona.avatar_url} crop={persona.avatar_crop} sizeClassName="h-12 w-12" />
        <div className="min-w-0">
          <h1 className="truncate text-2xl font-semibold">{t(':name\'s followers', { name: persona.display_name })}</h1>
          <p className="text-sm text-muted-foreground">
            {tc(':count person follows :name.|:count people follow :name.', count, { name: persona.display_name })}
          </p>
        </div>
      </header>
      {followers.length === 0 ? (
        <p className="text-sm text-muted-foreground">{t('No followers yet.')}</p>
      ) : (
        <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" aria-label={t(':name\'s followers', { name: persona.display_name })}>
          {followers.map((entry) => <FollowerRow key={entry.follower.id} entry={entry} />)}
        </ul>
      )}
      {meta.has_more && (
        <Button type="button" variant="outline" className="w-full" disabled={loadingMore} onClick={() => void loadMore()}>
          {loadingMore ? t('Loading…') : t('Load more')}
        </Button>
      )}
      <Toaster position="top-right" richColors closeButton />
    </main>
  );
}

export function PersonaFollowersPage() {
  const [initial] = useState(() => readInitialData<{
    personaFollowers?: { persona: PersonaCard; followers: PersonaFollowersData };
    profileViewAs?: ProfileViewAs | null;
  }>());
  const data = initial.personaFollowers;

  if (!data) {
    return (
      <main className={`${BROWSING_PAGE_WIDTH} px-4 py-8`}>
        <p role="alert" className="text-sm text-destructive">{t('These followers could not be loaded. Reload the page to try again.')}</p>
      </main>
    );
  }

  return <PersonaFollowersView persona={data.persona} initial={data.followers} viewAs={initial.profileViewAs ?? null} />;
}

const mountEl = document.getElementById('persona-followers');
if (mountEl) createRoot(mountEl).render(<PersonaFollowersPage />);
