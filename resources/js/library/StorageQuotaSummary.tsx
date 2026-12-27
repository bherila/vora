import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { t } from '@/lib/i18n';
import type { AccountStorageUsage } from '@/library/types';
import { formatBytes } from '@/media/types';

interface StorageQuotaSummaryProps {
  usage: AccountStorageUsage;
  /** Off where the page shows {@link StorageQuotaWarning} elsewhere, e.g. above the content. */
  showWarning?: boolean;
}

/** The allowance warning on its own, for pages that keep the summary out of the way. */
export function StorageQuotaWarning({ usage }: { usage: AccountStorageUsage }) {
  if (usage.warning === 'near_limit') return <Alert><AlertTitle>{t('Storage is nearly full')}</AlertTitle><AlertDescription>{t('You have used at least 90% of your allowance. Remove files you no longer need or ask an administrator for a larger limit.')}</AlertDescription></Alert>;
  if (usage.warning === 'limit_reached') return <Alert variant="destructive"><AlertTitle>{t('Storage allowance reached')}</AlertTitle><AlertDescription>{t('Remove files or ask an administrator to increase your limit before uploading or saving more media. Existing items and notes remain available.')}</AlertDescription></Alert>;
  if (usage.warning === 'unknown_size') return <Alert variant="destructive"><AlertTitle>{t('Storage sizes need checking')}</AlertTitle><AlertDescription>{t('Some active files have unknown sizes. New uploads and saves are paused until an administrator checks their storage metadata. Existing items and notes remain available.')}</AlertDescription></Alert>;
  return null;
}

export function StorageQuotaSummary({ usage, showWarning = true }: StorageQuotaSummaryProps) {
  const limit = usage.limit_bytes ?? null;
  const used = usage.used_bytes ?? usage.active_bytes;
  const reserved = usage.reserved_bytes ?? 0;
  const remaining = limit === null ? null : usage.remaining_bytes ?? Math.max(0, limit - used);
  const percent = limit === null ? 0 : limit === 0 ? 100 : Math.min(100, used / limit * 100);

  return <section aria-label={t('Storage allowance')} className="space-y-3">
    <div className="flex flex-wrap justify-between gap-2 text-sm">
      <p className="font-medium">{limit === null ? t(':used used · No storage limit', { used: formatBytes(used) }) : t(':used of :limit used', { used: formatBytes(used), limit: formatBytes(limit) })}</p>
      {remaining !== null && <p className="text-muted-foreground">{t(':remaining available', { remaining: formatBytes(remaining) })}</p>}
    </div>
    {limit !== null && <progress
      aria-label={t('Storage allowance used')}
      aria-valuetext={t(':used of :limit used', { used: formatBytes(used), limit: formatBytes(limit) })}
      max={100}
      value={percent}
      className="h-2 w-full overflow-hidden rounded-full [&::-moz-progress-bar]:bg-primary [&::-webkit-progress-bar]:bg-muted [&::-webkit-progress-value]:bg-primary"
    />}
    {reserved > 0 && <p className="text-xs text-muted-foreground">{t(':reserved reserved for unfinished uploads is included in your usage.', { reserved: formatBytes(reserved) })}</p>}
    <p className="text-xs text-muted-foreground">{t('Active uploads and saved originals count once per account. Deleted files kept for admin retention, notes, and viewing shared files do not use your allowance.')}</p>
    {showWarning && <StorageQuotaWarning usage={usage} />}
  </section>;
}
