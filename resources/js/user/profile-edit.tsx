import { type MouseEvent, useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';

import { READING_PAGE_WIDTH } from '@/components/page-width';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { initialLocationSettings, ProfileLocationSection } from '@/location/ProfileLocation';
import { type ProfileEditable, ProfileIdentityEditor } from '@/user/profile-identity-editor';

const DISCARD_PROMPT = t('Discard your unsaved profile changes?');

/**
 * Edit profile as a page (/me/edit): picture, profile details, interests and
 * location. Each section saves on its own, as it did in the old dialog; the
 * page warns before leaving while the profile or location form has unsaved
 * changes, or while a save is still in flight.
 */
export function ProfileEditPage() {
  const [editable] = useState<ProfileEditable | null>(() => readInitialData<{ profileEditable?: ProfileEditable }>().profileEditable ?? null);
  const [locationSettings] = useState(() => initialLocationSettings(editable?.location));
  const [profileDirty, setProfileDirty] = useState(false);
  const [locationDirty, setLocationDirty] = useState(false);
  const [locationSaving, setLocationSaving] = useState(false);
  const unsaved = profileDirty || locationDirty || locationSaving;
  const unsavedRef = useRef(unsaved);

  useEffect(() => { unsavedRef.current = unsaved; }, [unsaved]);

  useEffect(() => {
    const guard = (event: BeforeUnloadEvent): void => {
      if (!unsavedRef.current) return;
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', guard);
    return () => window.removeEventListener('beforeunload', guard);
  }, []);

  // The in-page link asks first, so leaving on purpose doesn't also hit the
  // browser's generic prompt.
  const confirmLeave = useCallback((event: MouseEvent<HTMLAnchorElement>): void => {
    if (!unsavedRef.current) return;
    if (window.confirm(DISCARD_PROMPT)) {
      unsavedRef.current = false;
    } else {
      event.preventDefault();
    }
  }, []);

  return (
    <main className={`${READING_PAGE_WIDTH} space-y-4 px-4 py-8`}>
      <a className="text-sm underline underline-offset-4" href="/me" onClick={confirmLeave}>
        {t('← Back to profile')}
      </a>
      <Card>
        <CardHeader>
          <CardTitle><h1>{t('Edit profile')}</h1></CardTitle>
          <CardDescription>
            {tx('This is how others see you. Account and security settings live in <a>Account settings</a>.', { a: (text) => <a className="underline underline-offset-4" href="/user/settings" onClick={confirmLeave}>{text}</a> })}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-5">
          {editable ? (
            <>
              <ProfileIdentityEditor editable={editable} onDirtyChange={setProfileDirty} />
              {locationSettings && (
                <ProfileLocationSection
                  settings={locationSettings}
                  onSavingChange={setLocationSaving}
                  onDirtyChange={setLocationDirty}
                />
              )}
            </>
          ) : (
            <p role="alert" className="text-sm text-destructive">{t('Your profile could not be loaded. Reload the page to try again.')}</p>
          )}
        </CardContent>
      </Card>
      <Toaster position="top-right" richColors closeButton />
    </main>
  );
}

const mount = document.getElementById('profile-edit');
if (mount) createRoot(mount).render(<ProfileEditPage />);
