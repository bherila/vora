import { ChevronDown, X } from 'lucide-react';
import { useEffect, useState } from 'react';

import { InterestPicker } from '@/components/interest-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { sameInterestIds } from '@/explore/exploreUrlState';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import type { MediaTypeFilter } from '@/media/types';

const TYPE_OPTIONS: ReadonlyArray<{ value: MediaTypeFilter; label: string }> = [
  { value: 'all', label: t('All') },
  { value: 'photo', label: t('Photos') },
  { value: 'video', label: t('Videos') },
];

interface ExploreFiltersProps {
  /** Omit to hide the photo/video toggle (stories and personas have no type). */
  type?: MediaTypeFilter | undefined;
  onTypeChange?: ((next: MediaTypeFilter) => void) | undefined;
  interestIds: number[];
  onInterestIdsChange: (next: number[]) => void;
  /** The viewer's own profile interests, which Explore opens filtered to. */
  defaultInterestIds: number[];
  /** Omit to hide the "Show my media" switch (media tab only). */
  includeOwn?: boolean | undefined;
  onIncludeOwnChange?: ((next: boolean) => void) | undefined;
  disabled?: boolean;
}

/** Interest names for the chips, so a selection reads without opening the picker. */
function useInterestNames(): Map<number, string> {
  const [names, setNames] = useState<Map<number, string>>(() => new Map());

  useEffect(() => {
    let active = true;
    fetchWrapper
      .get('/api/interests')
      .then((response) => {
        const data = (response as { data?: Array<{ id: number; name: string }> }).data ?? [];
        if (active) setNames(new Map(data.map((interest) => [interest.id, interest.name])));
      })
      .catch(() => {
        // Chips stay hidden; the count on the Interests button still shows the filter.
      });

    return () => {
      active = false;
    };
  }, []);

  return names;
}

/**
 * Explore's filters on one row: an optional photo/video toggle, the interest
 * picker behind a popover, and the chosen interests as removable chips.
 */
export function ExploreFilters({
  type,
  onTypeChange,
  interestIds,
  onInterestIdsChange,
  defaultInterestIds,
  includeOwn,
  onIncludeOwnChange,
  disabled = false,
}: ExploreFiltersProps) {
  const [open, setOpen] = useState(false);
  const names = useInterestNames();
  const showingDefaults = defaultInterestIds.length > 0 && sameInterestIds(interestIds, defaultInterestIds);
  const chips = interestIds.flatMap((id) => {
    const name = names.get(id);
    return name === undefined ? [] : [{ id, name }];
  });

  return (
    <div className="flex flex-wrap items-center gap-2">
      {type !== undefined && onTypeChange !== undefined && (
        <div role="group" aria-label={t('Filter by type')} className="inline-flex rounded-md border border-input bg-background p-0.5">
          {TYPE_OPTIONS.map((option) => (
            <Button
              key={option.value}
              type="button"
              size="sm"
              variant={type === option.value ? 'default' : 'ghost'}
              aria-pressed={type === option.value}
              disabled={disabled}
              onClick={() => onTypeChange(option.value)}
              className="h-7"
            >
              {option.label}
            </Button>
          ))}
        </div>
      )}

      {includeOwn !== undefined && onIncludeOwnChange !== undefined && (
        <label className="inline-flex items-center gap-2 px-1 text-sm">
          <Checkbox
            checked={includeOwn}
            disabled={disabled}
            onCheckedChange={(checked) => onIncludeOwnChange(checked === true)}
          />
          {t('Show my media')}
        </label>
      )}

      <Popover open={open} onOpenChange={setOpen}>
        <PopoverTrigger asChild>
          <Button type="button" size="sm" variant="outline" disabled={disabled}>
            {t('Interests')}
            {interestIds.length > 0 && (
              <span className="rounded-full bg-primary px-1.5 text-xs text-primary-foreground tabular-nums">{interestIds.length}</span>
            )}
            <ChevronDown className="h-4 w-4" aria-hidden="true" />
          </Button>
        </PopoverTrigger>
        <PopoverContent align="start" className="grid w-80 gap-3">
          <InterestPicker value={interestIds} onChange={onInterestIdsChange} disabled={disabled} />
          <div className="flex items-center justify-between">
            <Button type="button" size="sm" variant="ghost" disabled={disabled || interestIds.length === 0} onClick={() => onInterestIdsChange([])}>
              {t('Clear all')}
            </Button>
            <Button type="button" size="sm" onClick={() => setOpen(false)}>{t('Done')}</Button>
          </div>
        </PopoverContent>
      </Popover>

      {chips.length > 0 && (
        <ul aria-label={t('Selected interests')} className="flex flex-wrap gap-1.5">
          {chips.map((chip) => (
            <li key={chip.id}>
              <button
                type="button"
                disabled={disabled}
                aria-label={t('Remove :name', { name: chip.name })}
                onClick={() => onInterestIdsChange(interestIds.filter((id) => id !== chip.id))}
                className="inline-flex items-center gap-1 rounded-full bg-muted px-2.5 py-1 text-sm text-foreground hover:bg-muted/70 focus-visible:outline-2 focus-visible:outline-ring disabled:opacity-50"
              >
                {chip.name}
                <X className="h-3.5 w-3.5" aria-hidden="true" />
              </button>
            </li>
          ))}
        </ul>
      )}

      {defaultInterestIds.length > 0 && !showingDefaults && (
        <Button type="button" size="sm" variant="link" disabled={disabled} onClick={() => onInterestIdsChange(defaultInterestIds)}>
          {t('Reset to my interests')}
        </Button>
      )}
      {interestIds.length > 1 && (
        <Button type="button" size="sm" variant="link" disabled={disabled} onClick={() => onInterestIdsChange([])}>
          {t('Clear')}
        </Button>
      )}
    </div>
  );
}
