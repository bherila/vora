import { type FormEvent, useEffect, useRef, useState } from 'react';

import { AudienceField } from '@/community/AudienceField';
import { Avatar } from '@/components/avatar';
import { FileDropzone } from '@/components/media/FileDropzone';
import { UploadProgress } from '@/components/media/UploadProgress';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';
import { type Audience } from '@/lib/audience';
import { t } from '@/lib/i18n';
import type { BorderCrop } from '@/media/CroppedImage';
import { activeRestriction } from '@/restrictions';
import { uploadProfilePicture } from '@/user/profile-picture';

export interface ProfileSetupData {
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  profile_audience: Audience;
  audience_user_ids: number[];
}

/** The step's opening line, shared by the /upload card and the dialog. */
export const PROFILE_SETUP_INTRO = t('Your name and picture appear next to what you share.');

interface ProfileSetupStepProps {
  setup: ProfileSetupData;
  /** Go on with what the person was doing, once the profile is saved. */
  onDone: () => void;
  /** Go on without saving; defaults to onDone. Nothing is recorded. */
  onSkip?: () => void;
  /** The save button's label: what happens next. */
  continueLabel?: string;
  /**
   * 'card' stands alone on a page with its own heading; 'dialog' sits inside a
   * dialog that supplies the title and description.
   */
  variant?: 'card' | 'dialog';
}

/**
 * The step before an account shares something, until it saves it: the name and picture
 * shown beside what it shares, and who can see its profile. Browsing never
 * asks for this; sharing is the first time other people see the account.
 * Saving records it, so it is not asked again; skipping records nothing, so
 * the next share asks again. /upload shows it as a card before the file
 * picker; posts, comments and follow requests show it in a dialog
 * (useProfileSetupGate).
 */
export function ProfileSetupStep({ setup, onDone, onSkip = onDone, continueLabel = t('Continue to upload'), variant = 'card' }: ProfileSetupStepProps) {
  const uploadRestriction = activeRestriction('media.upload');
  const [displayName, setDisplayName] = useState(setup.display_name);
  const [audience, setAudience] = useState<Audience>(setup.profile_audience);
  const [audienceUserIds, setAudienceUserIds] = useState<number[]>(setup.audience_user_ids);
  const [preview, setPreview] = useState<string | null>(null);
  const [pictureProgress, setPictureProgress] = useState<number | null>(null);
  const [pictureMessage, setPictureMessage] = useState('');
  const [pictureError, setPictureError] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const pictureAbortRef = useRef<AbortController | null>(null);
  const pictureUploading = pictureProgress !== null;

  useEffect(() => () => {
    if (preview) URL.revokeObjectURL(preview);
  }, [preview]);

  useEffect(() => () => pictureAbortRef.current?.abort(), []);

  const onPictureChange = async (files: File[]): Promise<void> => {
    const file = files[0] ?? null;
    if (!file) return;
    if (!file.type.startsWith('image/')) {
      setPictureError(t('Profile pictures must be images, not videos.'));
      setPictureMessage('');
      return;
    }

    const controller = new AbortController();
    pictureAbortRef.current = controller;
    setPreview(URL.createObjectURL(file));
    setPictureProgress(0);
    setPictureError('');
    setPictureMessage('');
    try {
      setPictureMessage(await uploadProfilePicture(file, setPictureProgress, controller.signal));
    } catch (err) {
      setPreview(null);
      setPictureError(err instanceof DOMException && err.name === 'AbortError'
        ? t('Profile picture upload canceled.')
        : typeof err === 'string' ? err : t('Failed to upload profile picture.'));
    } finally {
      setPictureProgress(null);
      pictureAbortRef.current = null;
    }
  };

  const submit = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
    event.preventDefault();
    if (!displayName.trim()) {
      setError(t('Add the name people will see.'));
      return;
    }

    setSaving(true);
    setError('');
    try {
      await fetchWrapper.patch('/api/account', {
        display_name: displayName.trim(),
        profile_audience: audience,
        audience_user_ids: audience === 'specific' ? audienceUserIds : [],
      });
      await fetchWrapper.post('/api/account/profile-setup', {});
      onDone();
    } catch (err) {
      setError(typeof err === 'string' ? err : t('Failed to save your profile.'));
      setSaving(false);
    }
  };

  return (
    <section
      aria-labelledby={variant === 'card' ? 'profile-setup-title' : undefined}
      aria-label={variant === 'dialog' ? t('Profile') : undefined}
      className={variant === 'card' ? 'max-w-xl space-y-5 rounded-xl border bg-card p-5 text-card-foreground' : 'space-y-5'}
    >
      {variant === 'card' && (
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{t('Before you share')}</p>
          <h2 id="profile-setup-title" className="mt-1 text-xl font-semibold">{t('How people will see you')}</h2>
          <p className="mt-1 text-sm text-muted-foreground">
            {PROFILE_SETUP_INTRO} {t('You choose who sees each upload on the next step.')}
          </p>
        </div>
      )}

      <div className="space-y-3">
        <div className="flex items-center gap-4">
          <Avatar name={displayName || setup.display_name} src={preview ?? setup.avatar_url} crop={preview ? null : setup.avatar_crop} sizeClassName="h-16 w-16" />
          <div>
            <p className="font-medium">{t('Profile picture')}</p>
            <p className="text-sm text-muted-foreground">{t('Optional. An admin reviews it before others see it.')}</p>
          </div>
        </div>
        {pictureError && <Alert variant="destructive"><AlertDescription>{pictureError}</AlertDescription></Alert>}
        {pictureMessage && <Alert><AlertDescription>{pictureMessage}</AlertDescription></Alert>}
        {!uploadRestriction && !pictureUploading && (
          <FileDropzone
            accept="image/*"
            files={[]}
            label={t('Drop a profile picture here')}
            onFilesChange={(files) => void onPictureChange(files)}
            disabled={saving}
            helperText={t('One image. Drag and drop here, or click to browse.')}
          />
        )}
        {pictureUploading && (
          <UploadProgress label={t('Uploading profile picture…')} progress={pictureProgress} onCancel={() => pictureAbortRef.current?.abort()} />
        )}
      </div>

      {error && <Alert variant="destructive"><AlertDescription>{error}</AlertDescription></Alert>}

      <form className="space-y-4" onSubmit={(event) => void submit(event)}>
        <div className="space-y-1">
          <Label htmlFor="profile-setup-name">{t('Your name')}</Label>
          <Input id="profile-setup-name" value={displayName} onChange={(event) => setDisplayName(event.target.value)} autoComplete="nickname" maxLength={255} required />
        </div>
        <div className="space-y-1">
          <AudienceField
            audience={audience}
            onAudienceChange={setAudience}
            selectedUserIds={audienceUserIds}
            onSelectedUserIdsChange={setAudienceUserIds}
            label={t('Who can see your profile')}
            disabled={saving}
          />
          <p className="text-sm text-muted-foreground">{t('Restricted profiles stay listed so people can ask to follow you; only your details are hidden.')}</p>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          <Button type="submit" disabled={saving || pictureUploading}>{saving ? t('Saving…') : continueLabel}</Button>
          <Button type="button" variant="ghost" disabled={saving || pictureUploading} onClick={onSkip}>{t('Skip for now')}</Button>
        </div>
      </form>
    </section>
  );
}
