import { BookOpen, Images, MessageSquare, Pencil, UserPlus, Users } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { Avatar } from '@/components/avatar';
import { BlockButton } from '@/components/block-button';
import { FavoriteButton } from '@/components/favorite-button';
import { MuteButton } from '@/components/mute-button';
import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { ReportButton } from '@/components/report-button';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader } from '@/components/ui/card';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import type { BorderCrop } from '@/media/CroppedImage';
import { GENDER_OPTIONS, profileOptionLabel, USER_TYPE_OPTIONS } from '@/profile-options';
import { safeInternalUrl } from '@/security/dom-url';
import type { PersonaFollowersData } from '@/user/persona-followers';
import { MediaListTab, PostsListTab, StoriesListTab } from '@/user/profile-tabs';
import { type ProfileViewAs, ViewAsBanner } from '@/user/view-as-control';

interface PersonaInterest { id: number; name: string | null; }

/** Present only when the persona is Linked — a Separate persona's payload
 *  carries nothing that resolves to the human behind it. */
interface PersonaOwner { display_name: string; href: string; }

export interface PersonaProfileData {
  id: number;
  ulid: string;
  display_name: string;
  description: string | null;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  user_type: string | null;
  gender: string | null;
  is_owner: boolean;
  is_linked: boolean;
  owner: PersonaOwner | null;
  interests: PersonaInterest[];
  viewer_favorited: boolean;
  can_report: boolean;
  viewer_muted: boolean;
  viewer_block_id: number | null;
}

interface PersonaProfileViewProps {
  persona: PersonaProfileData;
  viewAs?: ProfileViewAs | null;
}

type TabKey = 'media' | 'stories' | 'posts';

interface TabDef { key: TabKey; label: string; icon: typeof Images }

const TABS: TabDef[] = [
  { key: 'media', label: t('Media'), icon: Images },
  { key: 'stories', label: t('Stories'), icon: BookOpen },
  { key: 'posts', label: t('Posts'), icon: MessageSquare },
];

/**
 * A persona's public page: the persona is the star — its name, avatar, and
 * work lead; the human behind it appears only as quiet page meta, and only
 * when the persona is Linked. This is the product's primary public surface
 * for a persona, so the layout mirrors the visitor profile: header card,
 * then content tabs with media first.
 */
export function PersonaProfileView({ persona, viewAs = null }: PersonaProfileViewProps) {
  const [tab, setTab] = useState<TabKey>('media');
  const [counts, setCounts] = useState<Record<TabKey, number> | null>(null);
  const [followData, setFollowData] = useState<PersonaFollowersData | null>(null);
  const [followPending, setFollowPending] = useState(false);
  const ulid = persona.ulid;
  const personaId = persona.id;
  const query = viewAs ? `?view_as=${viewAs.mode}` : '';
  const readOnly = viewAs !== null;

  const fetchFollowers = useCallback(async (): Promise<PersonaFollowersData | null> => {
    const response = await fetchWrapper.get(`/api/characters/${personaId}/followers${query}`) as { data: PersonaFollowersData };
    return response.data;
  }, [personaId, query]);

  useEffect(() => {
    let active = true;
    fetchWrapper.get(`/api/c/${ulid}/counts${query}`)
      .then((response) => { if (active) setCounts((response as { data: Record<TabKey, number> }).data); })
      .catch(() => { if (active) setCounts(null); });
    return () => { active = false; };
  }, [query, ulid]);

  useEffect(() => {
    // Following off: no follower count or Follow button (their routes 404).
    if (!moduleEnabled('following')) return;
    let active = true;
    fetchFollowers()
      .then((data) => { if (active) setFollowData(data); })
      .catch(() => { if (active) setFollowData(null); });
    return () => { active = false; };
  }, [fetchFollowers]);

  const followPersona = async (): Promise<void> => {
    setFollowPending(true);
    try {
      await fetchWrapper.post(`/api/characters/${persona.id}/follow`, {});
      setFollowData(await fetchFollowers());
      toast.success(t('You are now following :name.', { name: persona.display_name }));
    } catch (error) {
      toast.error(typeof error === 'string' ? error : t('Could not follow :name.', { name: persona.display_name }));
      setFollowData(await fetchFollowers().catch(() => null));
    } finally {
      setFollowPending(false);
    }
  };

  const followerCount = followData?.count ?? 0;
  const followerLabel = tc(':count follower|:count followers', followerCount);

  return (
    <div className={`${BROWSING_PAGE_WIDTH} space-y-6 px-4 py-8`}>
      {viewAs && <ViewAsBanner viewAs={viewAs} />}
      <a className="text-sm underline underline-offset-4" href="/explore">{t('← Explore')}</a>

      <Card>
        <CardHeader>
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="flex min-w-0 items-center gap-4">
              <Avatar name={persona.display_name} src={persona.avatar_url} crop={persona.avatar_crop} sizeClassName="h-20 w-20" />
              <div className="min-w-0">
                <h1 className="truncate text-2xl font-semibold leading-none">{persona.display_name}</h1>
                <CardDescription className="mt-1 flex flex-wrap items-center gap-2">
                  <Badge variant="secondary">{t('Persona')}</Badge>
                  {persona.user_type && <Badge variant="outline">{profileOptionLabel(USER_TYPE_OPTIONS, persona.user_type)}</Badge>}
                  {persona.gender && <Badge variant="outline">{profileOptionLabel(GENDER_OPTIONS, persona.gender)}</Badge>}
                </CardDescription>
                {/* Owner meta — rendered for Linked personas only. A Separate
                    persona's page never names the human behind it. */}
                {persona.owner && (
                  <p className="mt-2 text-sm text-muted-foreground">
                    {tx('A persona of <a>:name</a>', { a: (text) => <a className="font-medium text-foreground underline underline-offset-4" href={safeInternalUrl(persona.owner?.href) ?? '#'}>{text}</a>, name: persona.owner.display_name })}
                  </p>
                )}
                {followData && (
                  <Button variant="link" size="sm" className="mt-1 h-auto px-0 text-muted-foreground" asChild>
                    <a href={safeInternalUrl(`/c/${encodeURIComponent(ulid)}/followers${query}`) ?? '#'} aria-label={followerLabel}>
                      <Users className="h-4 w-4" aria-hidden="true" />
                      {followerLabel}
                    </a>
                  </Button>
                )}
              </div>
            </div>
            <div className="flex max-w-full flex-wrap items-center gap-2">
              {readOnly ? null : persona.is_owner ? (
                <Button variant="outline" asChild>
                  <a href={safeInternalUrl(`/c/${encodeURIComponent(ulid)}/edit`) ?? '#'}>
                    <Pencil className="h-4 w-4" aria-hidden="true" />{' '}{t('Edit persona')}
                  </a>
                </Button>
              ) : (
                <>
                  {moduleEnabled('following') && <Button
                    type="button"
                    size="sm"
                    disabled={followData === null || followData.viewer_is_following || followPending}
                    aria-label={followData?.viewer_is_following ? t('Following :name', { name: persona.display_name }) : t('Follow :name', { name: persona.display_name })}
                    onClick={() => void followPersona()}
                  >
                    <UserPlus className="h-4 w-4" aria-hidden="true" />
                    {followData?.viewer_is_following ? t('Following') : followPending ? t('Following…') : t('Follow')}
                  </Button>}
                  <FavoriteButton type="character" id={persona.id} initialFavorited={persona.viewer_favorited} />
                  <MuteButton
                    type="character"
                    id={persona.id}
                    displayName={persona.display_name}
                    initialMuted={persona.viewer_muted}
                  />
                  <BlockButton
                    type="character"
                    id={persona.id}
                    displayName={persona.display_name}
                    initialBlockId={persona.viewer_block_id}
                  />
                  {persona.can_report && <ReportButton type="character" id={persona.id} variant="ghost" />}
                </>
              )}
            </div>
          </div>
        </CardHeader>
        {(persona.description || persona.interests.length > 0) && (
          <CardContent className="space-y-4">
            {persona.description && <p className="whitespace-pre-line text-sm">{persona.description}</p>}
            {persona.interests.length > 0 && (
              <section aria-label={t('Interests')} className="flex flex-wrap gap-2">
                {persona.interests.map((interest) => interest.name && <Badge key={interest.id}>{interest.name}</Badge>)}
              </section>
            )}
          </CardContent>
        )}
      </Card>

      <div className="space-y-4">
        <div className="flex flex-wrap gap-2" role="group" aria-label={t('Persona content')}>
          {TABS.map(({ key, label, icon: Icon }) => (
            <Button key={key} type="button" size="sm" variant={tab === key ? 'default' : 'outline'} aria-pressed={tab === key} onClick={() => setTab(key)}>
              <Icon className="h-4 w-4" /> {label}
              {counts && typeof counts[key] === 'number' && <span className="ml-1 text-xs tabular-nums opacity-70">{counts[key]}</span>}
            </Button>
          ))}
        </div>
        {tab === 'media' && (
          <MediaListTab endpoint={`/api/c/${persona.ulid}/media${query}`} emptyTitle={t('No media to show.')} readOnly={readOnly} />
        )}
        {tab === 'stories' && (
          <StoriesListTab endpoint={`/api/c/${persona.ulid}/stories${query}`} emptyTitle={t('No stories to show.')} readOnly={readOnly} />
        )}
        {tab === 'posts' && <PostsListTab endpoint={`/api/c/${persona.ulid}/posts${query}`} emptyTitle={t('No posts to show.')} readOnly={readOnly} />}
      </div>

      {!readOnly && <Toaster position="top-right" richColors closeButton />}
    </div>
  );
}

export function PersonaProfilePage() {
  const initial = readInitialData<{
    personaProfile?: PersonaProfileData;
    profileViewAs?: ProfileViewAs | null;
  }>();
  const [persona] = useState<PersonaProfileData | null>(() => initial.personaProfile ?? null);

  if (!persona) return <div className={`${BROWSING_PAGE_WIDTH} px-4 py-8`}>{t('Loading persona...')}</div>;

  return <PersonaProfileView persona={persona} viewAs={initial.profileViewAs ?? null} />;
}

const mountEl = document.getElementById('persona-profile');
if (mountEl) createRoot(mountEl).render(<PersonaProfilePage />);
