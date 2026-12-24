import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { readInitialData } from '@/initialData';
import { moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';
import { ProfileMediaView } from '@/library/ProfileMediaView';

interface PrivacyCheckBootstrap {
  privacyCheck?: { characters?: { id: number; display_name: string }[] };
}

/**
 * Review what you share: your profile and persona media grouped by who can see
 * it, widest first, with public links and Explore listing called out. The
 * listing, filters and bulk privacy edit are the Library's Profile media view.
 */
export function PrivacyCheckPage() {
  const characters = moduleEnabled('personas') ? readInitialData<PrivacyCheckBootstrap>().privacyCheck?.characters ?? [] : [];

  return (
    <main className={`mx-auto w-full ${BROWSING_PAGE_WIDTH} space-y-6 px-4 py-6`}>
      <header className="space-y-2">
        <h1 className="text-2xl font-semibold">{t('Privacy check')}</h1>
        <p className="max-w-3xl text-sm text-muted-foreground">
          {characters.length > 0 ? t('See who can see each photo and video you’ve posted, as yourself or as a persona. Pick a group to review it, then select items to change who can see them. Open an item to revoke its public links.') : t('See who can see each photo and video you’ve posted. Pick a group to review it, then select items to change who can see them. Open an item to revoke its public links.')}
        </p>
      </header>
      <ProfileMediaView characters={characters} variant="privacy" />
      <Toaster position="top-right" richColors closeButton />
    </main>
  );
}

const mount = document.getElementById('privacy-check');
if (mount) createRoot(mount).render(<PrivacyCheckPage />);
