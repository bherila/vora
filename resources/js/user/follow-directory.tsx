import { useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { Avatar } from '@/components/avatar';
import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { type PersonaDiscoveryItem,PersonaGrid } from '@/explore/PersonaGrid';
import { readInitialData } from '@/initialData';
import { t, tc } from '@/lib/i18n';
import { NearbyPeople } from '@/location/NearbyPeople';
import type { BorderCrop } from '@/media/CroppedImage';
import { GENDER_OPTIONS, profileOptionLabel, USER_TYPE_OPTIONS } from '@/profile-options';
import { safeInternalUrl } from '@/security/dom-url';

interface DirectoryUser {
  id: number;
  display_name: string;
  avatar_url?: string | null;
  avatar_crop?: BorderCrop | null;
  restricted: boolean;
  user_type: string | null;
  gender: string | null;
  // Null for restricted profiles, whose interest overlap is hidden from the viewer.
  matching_interests_count: number | null;
  interest_match_score: number | null;
}

function FollowDirectoryPage() {
  const [users] = useState<DirectoryUser[]>(() => readInitialData<{ followDirectory?: DirectoryUser[] }>().followDirectory ?? []);
  const [personas] = useState<PersonaDiscoveryItem[]>(
    () => readInitialData<{ followDirectoryPersonas?: PersonaDiscoveryItem[] }>().followDirectoryPersonas ?? [],
  );
  const [query, setQuery] = useState('');

  const filtered = useMemo(() => {
    const term = query.trim().toLowerCase();
    if (!term) return users;
    return users.filter((user) => user.display_name.toLowerCase().includes(term));
  }, [users, query]);

  const filteredPersonas = useMemo(() => {
    const term = query.trim().toLowerCase();
    if (!term) return personas;
    return personas.filter((persona) => persona.display_name.toLowerCase().includes(term));
  }, [personas, query]);

  return (
    <div className={`${BROWSING_PAGE_WIDTH} space-y-6 px-4 py-8`}>
      <div>
        <h1 className="text-2xl font-bold">{t('Browse people')}</h1>
        <p className="text-sm text-muted-foreground">{t('View profiles, request to follow people, and discover their personas.')}</p>
      </div>
      <NearbyPeople />
      <h2 className="text-lg font-semibold">{t('All people')}</h2>
      <Input
        type="search"
        value={query}
        onChange={(event) => setQuery(event.target.value)}
        placeholder={t('Search by name')}
        aria-label={t('Search people and personas by name')}
      />
      <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
        {filtered.map((user) => (
          <Card key={user.id}>
            <CardHeader>
              <div className="flex items-center gap-3">
                <Avatar name={user.display_name} src={user.avatar_url} crop={user.avatar_crop} sizeClassName="h-10 w-10" />
                <div className="min-w-0">
                  <CardTitle className="truncate">{user.display_name}</CardTitle>
                  <CardDescription className="mt-1 flex flex-wrap gap-2">
                    {user.user_type && <Badge variant="outline">{profileOptionLabel(USER_TYPE_OPTIONS, user.user_type)}</Badge>}
                    {user.gender && <Badge variant="outline">{profileOptionLabel(GENDER_OPTIONS, user.gender)}</Badge>}
                    {user.interest_match_score !== null && <Badge variant="outline">{t(':interest_match_score% interest match', { interest_match_score: user.interest_match_score })}</Badge>}
                    {user.matching_interests_count !== null && user.matching_interests_count > 0 && (
                      <Badge variant="outline">{tc(':count shared', user.matching_interests_count)}</Badge>
                    )}
                    {user.restricted && <Badge variant="outline">{t('Private')}</Badge>}
                  </CardDescription>
                </div>
              </div>
            </CardHeader>
            <CardContent>
              <a
                className="text-sm font-medium underline underline-offset-4"
                href={safeInternalUrl(`/users/${user.id}`) ?? '#'}
              >
                {t('View profile')}
              </a>
            </CardContent>
          </Card>
        ))}
        {filtered.length === 0 && (
          <Card className="md:col-span-2 lg:col-span-3">
            <CardHeader>
              <CardTitle>{query.trim() ? t('No matching users yet') : t('No one to browse yet')}</CardTitle>
              <CardDescription>
                {query.trim()
                  ? t('We could not find anyone named “:query”. Try a different search or clear the filter.', { query: query.trim() })
                  : t('When more approved members join, this page will sort them by how closely their interests match yours.')}
              </CardDescription>
            </CardHeader>
            <CardContent className="text-sm text-muted-foreground">
              {t('Add interests on your profile to make future recommendations more relevant.')}
            </CardContent>
          </Card>
        )}
      </div>

      {/* Personas stand apart from people: following the work, not the person.
          Only personas opted into discovery are listed here — the cards never
          reference the human behind them. */}
      {filteredPersonas.length > 0 && (
        <section aria-label={t('Personas')} className="space-y-3">
          <div>
            <h2 className="text-lg font-semibold">{t('Personas')}</h2>
            <p className="text-sm text-muted-foreground">{t('Characters made by members, with pages of their own.')}</p>
          </div>
          <PersonaGrid items={filteredPersonas} />
        </section>
      )}
    </div>
  );
}

const mountEl = document.getElementById('follow-directory');
if (mountEl) createRoot(mountEl).render(<FollowDirectoryPage />);
