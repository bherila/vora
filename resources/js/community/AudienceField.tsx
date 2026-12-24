import { useState } from 'react';

import { Label } from '@/components/ui/label';
import { type Audience, AUDIENCE_SELECT_OPTIONS, AUDIENCE_WITH_SPECIFIC_OPTIONS } from '@/lib/audience';
import { t } from '@/lib/i18n';

import { UserPicker } from './UserPicker';

type SpecificRelationship = 'all' | 'mutuals';

interface AudienceFieldProps {
  audience: Audience;
  onAudienceChange: (audience: Audience) => void;
  selectedUserIds: number[];
  onSelectedUserIdsChange: (ids: number[]) => void;
  disabled?: boolean;
  label?: string;
  specificRelationship?: SpecificRelationship;
  /**
   * Offer "Only me" as its own choice instead of folding it into "Only me /
   * specific people". It is stored as specific people with nobody picked, so
   * only surfaces that accept an empty allowlist may turn this on.
   */
  offerOnlyMe?: boolean;
}

const ONLY_ME = 'only-me';

export function AudienceField({
  audience,
  onAudienceChange,
  selectedUserIds,
  onSelectedUserIdsChange,
  disabled = false,
  label = t('Who can see this?'),
  specificRelationship = 'all',
  offerOnlyMe = false,
}: AudienceFieldProps) {
  // "Specific people" with nobody picked yet and "Only me" store the same
  // value, so remember which one was chosen.
  const [onlyMe, setOnlyMe] = useState(() => offerOnlyMe && audience === 'specific' && selectedUserIds.length === 0);
  const showingOnlyMe = offerOnlyMe && onlyMe && audience === 'specific';
  const options = offerOnlyMe
    ? [...AUDIENCE_SELECT_OPTIONS, { value: 'specific', label: t('Specific people') }, { value: ONLY_ME, label: t('Only me') }]
    : AUDIENCE_WITH_SPECIFIC_OPTIONS;

  const change = (value: string): void => {
    if (value === ONLY_ME) {
      setOnlyMe(true);
      onAudienceChange('specific');
      onSelectedUserIdsChange([]);
      return;
    }
    setOnlyMe(false);
    onAudienceChange(value as Audience);
  };

  return (
    <div className="grid gap-2">
      <Label htmlFor="audience-selector">{label}</Label>
      <select
        id="audience-selector"
        className="h-9 rounded-md border border-input bg-background px-2 text-sm"
        value={showingOnlyMe ? ONLY_ME : audience}
        onChange={(event) => change(event.target.value)}
        disabled={disabled}
      >
        {options.map((option) => (
          <option key={option.value} value={option.value}>{option.label}</option>
        ))}
      </select>
      {audience === 'specific' && !showingOnlyMe && (
        <>
          <UserPicker
            selectedIds={selectedUserIds}
            onChange={onSelectedUserIdsChange}
            disabled={disabled}
            relationship={specificRelationship}
          />
          {offerOnlyMe && selectedUserIds.length === 0 && (
            <p className="text-xs text-muted-foreground">{t('Pick at least one person. Until you do, only you can see it.')}</p>
          )}
        </>
      )}
    </div>
  );
}
