import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { Button } from '@/components/ui/button';
import { readInitialData } from '@/initialData';
import { moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';
import { ProfileMediaView } from '@/library/ProfileMediaView';

interface YourMediaBootstrap {
  yourMedia?: { characters?: { id: number; display_name: string }[] };
}

/**
 * Your media: the owner's uploads outside events and the Library, on every
 * instance. Uploads that were never submitted show here (only the owner can
 * see them) with a filter and "Delete all not submitted".
 */
export function YourMediaPage() {
  const characters = moduleEnabled('personas') ? readInitialData<YourMediaBootstrap>().yourMedia?.characters ?? [] : [];
  const profiles = moduleEnabled('galleries');

  return (
    <main className={`mx-auto w-full ${BROWSING_PAGE_WIDTH} space-y-6 px-4 py-6`}>
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div className="space-y-2">
          <h1 className="text-2xl font-semibold">{t('Your media')}</h1>
          <p className="max-w-3xl text-sm text-muted-foreground">
            {profiles
              ? <>{characters.length > 0 ? t('Photos and videos you’ve uploaded to your profile and personas, and uploads you haven’t submitted yet. Select items to change who can see them.') : t('Photos and videos you’ve uploaded to your profile, and uploads you haven’t submitted yet. Select items to change who can see them.')}</>
              : <>{t('Uploads you haven’t submitted yet. Only you can see them.')}</>}
          </p>
        </div>
        <Button asChild><a href="/upload">{t('Upload')}</a></Button>
      </header>
      <ProfileMediaView characters={characters} variant="uploads" />
      <Toaster position="top-right" richColors closeButton />
    </main>
  );
}

const mount = document.getElementById('your-media');
if (mount) createRoot(mount).render(<YourMediaPage />);
