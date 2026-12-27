import { Globe, Lock, Users } from 'lucide-react';

import { HelpHint } from '@/components/help-hint';
import type { Audience } from '@/lib/audience';
import { t } from '@/lib/i18n';

interface PrivacyBadgeProps {
  audience: Audience;
  discoverable?: boolean;
  className?: string;
}

const COPY: Record<Audience, { label: string; detail: string }> = {
  everyone: { label: t('Everyone'), detail: t('Anyone signed in can see this.') },
  followers: { label: t('Followers only'), detail: t('Only people who follow you can see this.') },
  mutuals: { label: t('Mutuals only'), detail: t('Only people you follow who also follow you can see this.') },
  specific: { label: t('Specific people'), detail: t('Only the specific people you chose can see this.') },
};

/**
 * An owner-facing privacy indicator: a lock/globe icon that opens a popover
 * explaining exactly who can see the item it sits on. Shown only to the owner,
 * so it never leaks an item's audience to other viewers. A specialisation of
 * {@link HelpHint} styled to sit on top of media thumbnails.
 */
export function PrivacyBadge({ audience, discoverable = false, className }: PrivacyBadgeProps) {
  const copy = COPY[audience];
  const Icon = audience === 'everyone' ? Globe : audience === 'specific' ? Lock : Users;

  return (
    <HelpHint
      label={copy.label}
      icon={Icon}
      className={`bg-background/80 p-1.5 shadow-sm backdrop-blur ${className ?? ''}`}
    >
      <p>{copy.detail}</p>
      {audience === 'everyone' && (
        <p className="mt-2 text-xs">
          {discoverable ? t('Also shown in Explore.') : t('Not shown in Explore — reachable by direct link or your profile.')}
        </p>
      )}
    </HelpHint>
  );
}

interface PrivacyLabelProps {
  audience: Audience;
  discoverable?: boolean;
  /**
   * For a Specific-people item: true when it is shared with nobody else, false
   * when it has chosen people, absent when the caller doesn't know.
   */
  onlyMe?: boolean;
  className?: string;
}

/**
 * The same owner-facing indicator as {@link PrivacyBadge}, as inline text (an
 * icon and a short label) for bylines, so the owner sees at a glance who can
 * see their own post without opening anything. Render it only for the owner.
 */
export function PrivacyLabel({ audience, discoverable = false, onlyMe, className }: PrivacyLabelProps) {
  const copy = COPY[audience];
  const label = audience === 'specific' && onlyMe !== undefined ? (onlyMe ? t('Only me') : t('Chosen people')) : copy.label;
  const detail = audience === 'specific' && onlyMe
    ? t('Only you can see this.')
    : audience === 'everyone'
      ? `${copy.detail} ${discoverable ? t('Also shown in Explore.') : t('Not shown in Explore.')}`
      : copy.detail;
  const Icon = audience === 'everyone' ? Globe : audience === 'specific' ? Lock : Users;

  return (
    <span className={`inline-flex items-center gap-1 ${className ?? ''}`} title={detail} data-test="privacy-label">
      <Icon className="h-3 w-3 shrink-0" aria-hidden="true" />
      <span>{label}</span>
      <span className="sr-only">: {detail}</span>
    </span>
  );
}
