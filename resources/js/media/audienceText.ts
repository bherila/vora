import type { Audience } from '@/lib/audience';
import { t, tc } from '@/lib/i18n';

/** Who an audience setting lets in, mid-sentence. `persona` is the owner's name, or null for the viewer. */
export function audienceReaders(audience: Audience, picked: number, persona: string | null): string {
  switch (audience) {
    case 'specific': return tc('the person you picked|the :count people you picked', picked);
    case 'everyone': return t('anyone signed in');
    case 'followers': return persona === null ? t('people who follow you') : t('people who follow :name', { name: persona });
    case 'mutuals': return persona === null ? t('your mutuals') : t(':name\'s mutuals', { name: persona });
  }
}

interface ProfileSharing {
  /** From audienceReaders(), or a phrase in its place. */
  readers: string;
  /** Files in the upload: the sentence says "this upload" or "these uploads". */
  count: number;
  persona: string | null;
  skipReview: boolean;
}

/** "After review, your mutuals can see these uploads on your profile." */
export function profileSharingText({ readers, count, persona, skipReview }: ProfileSharing): string {
  const params = { readers, name: persona };
  if (skipReview) {
    const text = persona === null
      ? tc(':readers can see this upload on your profile.|:readers can see these uploads on your profile.', count, params)
      : tc(':readers can see this upload on :name\'s profile.|:readers can see these uploads on :name\'s profile.', count, params);
    return text.charAt(0).toUpperCase() + text.slice(1);
  }

  return persona === null
    ? tc('After review, :readers can see this upload on your profile.|After review, :readers can see these uploads on your profile.', count, params)
    : tc('After review, :readers can see this upload on :name\'s profile.|After review, :readers can see these uploads on :name\'s profile.', count, params);
}
