import { type FormEvent, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { AudienceField } from '@/community/AudienceField';
import { FileDropzone } from '@/components/media/FileDropzone';
import { UploadProgress } from '@/components/media/UploadProgress';
import { ProfileOptionButtonGroup, ProfileOptionCheckboxGroup } from '@/components/profile-option-fields';
import { RestrictionNotice } from '@/components/restriction-notice';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { fetchWrapper } from '@/fetchWrapper';
import { loadInterests, persistRatings } from '@/interests/api';
import { InterestRatingList, type RatableInterest } from '@/interests/interest-rating-list';
import { type Audience } from '@/lib/audience';
import { t } from '@/lib/i18n';
import { type LocationSettings } from '@/location/types';
import { GENDER_OPTIONS, normalizeProfileOptionValue, normalizeProfileSelections, USER_TYPE_OPTIONS } from '@/profile-options';
import { activeRestriction } from '@/restrictions';
import { uploadProfilePicture } from '@/user/profile-picture';

export interface ProfileEditable {
  name: string;
  email: string;
  display_name: string;
  bio: string | null;
  pronouns: string | null;
  gender: string | null;
  gender_other: string | null;
  user_type: string | null;
  user_type_other: string | null;
  preferred_user_types: string[];
  preferred_genders: string[];
  profile_audience: Audience;
  audience_user_ids: number[];
  can_manage_interests: boolean;
  /** Account-only location settings, edited separately from this form. */
  location?: LocationSettings;
}

export interface ProfileSummary {
  display_name: string;
  bio: string | null;
  pronouns: string | null;
  user_type: string | null;
  gender: string | null;
}

interface ProfileIdentityEditorProps {
  editable: ProfileEditable;
  onSaved?: (summary: ProfileSummary) => void;
  /** Whether the profile form differs from what was last saved (for a leave-page warning). */
  onDirtyChange?: (dirty: boolean) => void;
}

interface AccountUpdateResponse {
  success: boolean;
  data?: ProfileSummary;
  message?: string;
}

function blankToNull(value: string): string | null {
  const trimmed = value.trim();
  return trimmed === '' ? null : trimmed;
}

function selectionsToPayload(values: string[]): string[] | null {
  return values.length > 0 ? values : null;
}

/**
 * Inline editor for the user's public identity, shown on /me. It owns exactly the
 * fields that describe a profile (name passes through unchanged); the account and
 * security concerns (real name, email, notifications, password, deletion) stay in
 * Settings. Reuses the existing /api/account and profile-picture endpoints so
 * there is no parallel validation.
 */
export function ProfileIdentityEditor({ editable, onSaved, onDirtyChange }: ProfileIdentityEditorProps) {
  const uploadRestriction = activeRestriction('media.upload');
  const [displayName, setDisplayName] = useState(editable.display_name);
  const [bio, setBio] = useState(editable.bio ?? '');
  const [pronouns, setPronouns] = useState(editable.pronouns ?? '');
  const [gender, setGender] = useState(normalizeProfileOptionValue(GENDER_OPTIONS, editable.gender));
  const [genderOther, setGenderOther] = useState(editable.gender_other ?? '');
  const [userType, setUserType] = useState(normalizeProfileOptionValue(USER_TYPE_OPTIONS, editable.user_type));
  const [userTypeOther, setUserTypeOther] = useState(editable.user_type_other ?? '');
  const [preferredUserTypes, setPreferredUserTypes] = useState(normalizeProfileSelections(USER_TYPE_OPTIONS, editable.preferred_user_types));
  const [preferredGenders, setPreferredGenders] = useState(normalizeProfileSelections(GENDER_OPTIONS, editable.preferred_genders));
  const [audience, setAudience] = useState<Audience>(editable.profile_audience);
  const [audienceUserIds, setAudienceUserIds] = useState<number[]>(editable.audience_user_ids);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  // The form as last saved; anything else is an unsaved change. Picture and
  // interest changes save as they happen, so they never count.
  const formSnapshot = JSON.stringify([displayName, bio, pronouns, gender, genderOther, userType, userTypeOther, preferredUserTypes, preferredGenders, audience, audienceUserIds]);
  const [savedSnapshot, setSavedSnapshot] = useState(formSnapshot);
  const dirty = formSnapshot !== savedSnapshot;

  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);

  const [pictureUploading, setPictureUploading] = useState(false);
  const [pictureProgress, setPictureProgress] = useState(0);
  const [pictureMessage, setPictureMessage] = useState('');
  const [pictureError, setPictureError] = useState('');
  const pictureAbortRef = useRef<AbortController | null>(null);

  const [interests, setInterests] = useState<RatableInterest[]>([]);

  useEffect(() => {
    if (!editable.can_manage_interests) return;
    let active = true;
    loadInterests(null)
      .then(({ interests: loaded }) => { if (active) setInterests(loaded); })
      .catch(() => { /* interests are optional; the rest of the editor still works */ });
    return () => { active = false; };
  }, [editable.can_manage_interests]);

  const saveInterest = async (interestId: number, level: number): Promise<void> => {
    try {
      await persistRatings(null, [{ interest_id: interestId, level }]);
      setInterests((current) => current.map((item) => item.id === interestId ? { ...item, rating: level } : item));
      toast.success(t('Interest saved.'));
    } catch (err) {
      toast.error(typeof err === 'string' ? err : t('Failed to save interest.'));
      throw err; // keep the row pending for retry
    }
  };

  const clearInterest = async (interestId: number): Promise<void> => {
    try {
      await persistRatings(null, [{ interest_id: interestId, level: null }]);
      setInterests((current) => current.map((item) => item.id === interestId ? { ...item, rating: null } : item));
    } catch (err) {
      toast.error(typeof err === 'string' ? err : t('Failed to clear interest.'));
    }
  };

  const submit = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
    event.preventDefault();
    if (!displayName.trim()) { setError(t('Display name is required.')); return; }
    if (gender === 'other' && !genderOther.trim()) { setError(t('Specify your gender when choosing Other.')); return; }
    if (userType === 'other' && !userTypeOther.trim()) { setError(t('Specify your type when choosing Other.')); return; }

    setSaving(true);
    setError('');
    try {
      const response = await fetchWrapper.patch('/api/account', {
        // name + email are required by the endpoint; pass them through unchanged
        // so this editor never touches account/security fields.
        name: editable.name,
        email: editable.email,
        display_name: displayName.trim(),
        bio: blankToNull(bio),
        pronouns: blankToNull(pronouns),
        gender: blankToNull(gender),
        gender_other: gender === 'other' ? blankToNull(genderOther) : null,
        user_type: blankToNull(userType),
        user_type_other: userType === 'other' ? blankToNull(userTypeOther) : null,
        preferred_user_types: selectionsToPayload(preferredUserTypes),
        preferred_genders: selectionsToPayload(preferredGenders),
        profile_audience: audience,
        audience_user_ids: audience === 'specific' ? audienceUserIds : [],
      }) as AccountUpdateResponse;
      toast.success(t('Profile updated.'));
      setSavedSnapshot(formSnapshot);
      onSaved?.({
        display_name: response.data?.display_name ?? displayName.trim(),
        bio: response.data ? response.data.bio : blankToNull(bio),
        pronouns: response.data ? response.data.pronouns : blankToNull(pronouns),
        user_type: response.data?.user_type ?? blankToNull(userType),
        gender: response.data?.gender ?? blankToNull(gender),
      });
    } catch (err) {
      setError(typeof err === 'string' ? err : t('Failed to update profile.'));
    } finally {
      setSaving(false);
    }
  };

  const onPictureChange = async (selectedFiles: File[]): Promise<void> => {
    const file = selectedFiles[0] ?? null;
    if (!file) return;
    if (!file.type.startsWith('image/')) {
      setPictureError(t('Profile pictures must be images, not videos.'));
      setPictureMessage('');
      return;
    }

    const abortController = new AbortController();
    pictureAbortRef.current = abortController;
    setPictureUploading(true);
    setPictureProgress(0);
    setPictureError('');
    setPictureMessage('');

    try {
      setPictureMessage(await uploadProfilePicture(file, setPictureProgress, abortController.signal));
    } catch (err) {
      if (err instanceof DOMException && err.name === 'AbortError') {
        setPictureError(t('Profile picture upload canceled.'));
      } else {
        setPictureError(typeof err === 'string' ? err : t('Failed to upload profile picture.'));
      }
    } finally {
      setPictureUploading(false);
      pictureAbortRef.current = null;
    }
  };

  const removePicture = async (): Promise<void> => {
    setPictureError('');
    setPictureMessage('');
    try {
      await fetchWrapper.delete('/api/account/profile-picture', {});
      setPictureMessage(t('Profile picture removed.'));
    } catch (err) {
      setPictureError(typeof err === 'string' ? err : t('Failed to remove profile picture.'));
    }
  };

  return (
    <div className="space-y-5">
      <div className="space-y-3 rounded-lg border border-border p-4">
        <div>
          <h3 className="font-medium">{t('Profile picture')}</h3>
          <p className="text-sm text-muted-foreground">{t('An admin reviews new images before other users can see them.')}</p>
        </div>
        {pictureError && <Alert variant="destructive"><AlertDescription>{pictureError}</AlertDescription></Alert>}
        {pictureMessage && <Alert><AlertDescription>{pictureMessage}</AlertDescription></Alert>}
        {uploadRestriction ? (
          <RestrictionNotice restriction={uploadRestriction} />
        ) : (
          <FileDropzone
            accept="image/*"
            files={[]}
            label={t('Drop a profile image here')}
            onFilesChange={(nextFiles) => void onPictureChange(nextFiles)}
            disabled={pictureUploading}
            helperText={t('Select one image. Drag and drop here, or click to browse.')}
          />
        )}
        {pictureUploading && (
          <UploadProgress label={t('Uploading profile picture…')} progress={pictureProgress} onCancel={() => pictureAbortRef.current?.abort()} />
        )}
        <Button type="button" variant="outline" size="sm" disabled={pictureUploading} onClick={() => void removePicture()}>
          {t('Remove current picture')}
        </Button>
      </div>

      {error && <Alert variant="destructive"><AlertDescription>{error}</AlertDescription></Alert>}

      <form className="space-y-4" onSubmit={(event) => void submit(event)}>
        <div className="space-y-1">
          <Label htmlFor="me-display-name">{t('Display name')}</Label>
          <Input id="me-display-name" value={displayName} onChange={(event) => setDisplayName(event.target.value)} autoComplete="nickname" required />
        </div>
        <div className="space-y-1">
          <Label htmlFor="me-pronouns">{t('Pronouns')}</Label>
          <Input id="me-pronouns" value={pronouns} onChange={(event) => setPronouns(event.target.value)} placeholder={t('e.g. she/her')} maxLength={40} autoComplete="off" />
        </div>
        <div className="space-y-1">
          <Label htmlFor="me-bio">{t('Bio')}</Label>
          <Textarea id="me-bio" value={bio} onChange={(event) => setBio(event.target.value)} rows={4} maxLength={1000} placeholder={t('A few lines about you — shown at the top of your profile.')} />
        </div>
        <ProfileOptionButtonGroup legend={t('User type')} name="me-user-type" options={USER_TYPE_OPTIONS} value={userType} onChange={setUserType} />
        {userType === 'other' && (
          <div className="space-y-1">
            <Label htmlFor="me-user-type-other">{t('Other user type')}</Label>
            <Input id="me-user-type-other" value={userTypeOther} onChange={(event) => setUserTypeOther(event.target.value)} required />
          </div>
        )}
        <ProfileOptionButtonGroup legend={t('Gender')} name="me-gender" options={GENDER_OPTIONS} value={gender} onChange={setGender} />
        {gender === 'other' && (
          <div className="space-y-1">
            <Label htmlFor="me-gender-other">{t('Other gender')}</Label>
            <Input id="me-gender-other" value={genderOther} onChange={(event) => setGenderOther(event.target.value)} required />
          </div>
        )}
        <ProfileOptionCheckboxGroup legend={t('User types you want to see')} description={t('Used for discovery and matching.')} name="me-preferred-user-types" options={USER_TYPE_OPTIONS} values={preferredUserTypes} onChange={setPreferredUserTypes} />
        <ProfileOptionCheckboxGroup legend={t('Genders you want to see')} description={t('Used for discovery and matching.')} name="me-preferred-genders" options={GENDER_OPTIONS} values={preferredGenders} onChange={setPreferredGenders} />
        <div className="space-y-2">
          <AudienceField audience={audience} onAudienceChange={setAudience} selectedUserIds={audienceUserIds} onSelectedUserIdsChange={setAudienceUserIds} label={t('Who can see your profile')} />
          <p className="text-sm text-muted-foreground">{t('Restricted profiles stay listed so people can still request to follow you — only your details are hidden.')}</p>
        </div>
        <Button type="submit" disabled={saving}>{saving ? t('Saving…') : t('Save profile')}</Button>
      </form>

      {editable.can_manage_interests && (
        <div className="space-y-2 border-t border-border pt-4">
          <h3 className="font-medium">{t('Your interests')}</h3>
          <p className="text-sm text-muted-foreground">{t('Rate interests from -10 to +10. Characters inherit these unless you set custom interests.')}</p>
          <InterestRatingList interests={interests} onSave={saveInterest} onClear={clearInterest} />
        </div>
      )}
    </div>
  );
}
