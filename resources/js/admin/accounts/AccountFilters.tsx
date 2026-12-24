import { Search } from 'lucide-react';

import { FILTERS, type UserFilter } from '@/admin/accounts/types';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t } from '@/lib/i18n';

interface AccountFiltersProps {
  filter: UserFilter;
  counts: Record<UserFilter, number>;
  loading: boolean;
  query: string;
  onQuery: (query: string) => void;
  onFilter: (filter: UserFilter) => void;
  onSearch: () => void;
}

/** The status buttons and the search box above the list. */
export function AccountFilters({ filter, counts, loading, query, onQuery, onFilter, onSearch }: AccountFiltersProps) {
  return (
    <div className="mb-4 flex flex-wrap items-center gap-3">
      <div role="group" aria-label={t('Filter users')} className="flex flex-wrap gap-1 rounded-lg border bg-muted/40 p-1">
        {FILTERS.filter((item) => (item.value !== 'deleted' && item.value !== 'appeals') || counts[item.value] > 0 || filter === item.value).map((item) => {
          const active = filter === item.value;
          const highlight = (item.value === 'pending' || item.value === 'appeals') && counts[item.value] > 0;

          return (
            <button
              key={item.value}
              type="button"
              aria-pressed={active}
              disabled={loading}
              onClick={() => onFilter(item.value)}
              className={`inline-flex h-8 items-center gap-1.5 rounded-md px-3 text-sm ${active ? 'bg-background font-semibold shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
            >
              {item.label}
              <span className={highlight ? 'rounded-full bg-amber-500/20 px-1.5 text-xs font-semibold text-amber-800 dark:text-amber-300' : 'text-xs text-muted-foreground'}>
                {counts[item.value]}
              </span>
            </button>
          );
        })}
      </div>
      <form className="flex min-w-0 flex-1 items-center gap-2" onSubmit={(event) => { event.preventDefault(); onSearch(); }}>
        <div className="relative min-w-0 flex-1">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
          <Input
            type="search"
            maxLength={100}
            aria-label={t('Search users')}
            placeholder={t('Search name, display name or email')}
            className="pl-9"
            value={query}
            onChange={(event) => onQuery(event.target.value)}
          />
        </div>
        <Button type="submit" variant="outline" disabled={loading}>{t('Search')}</Button>
      </form>
    </div>
  );
}
