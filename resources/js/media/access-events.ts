import { formatLocale, t } from '@/lib/i18n';
import { formatBytes } from '@/media/types';

/** Records of who viewed, played or downloaded what. Admins only. */

export type AccessKind = 'view' | 'play' | 'download' | 'archive_download';

export interface AccessEvent {
  id: number;
  kind: AccessKind;
  bytes_sent: number | null;
  completed: boolean | null;
  at: string;
}

export const ACCESS_FILTERS: { kind: AccessKind | ''; label: string }[] = [
  { kind: '', label: t('All') },
  { kind: 'view', label: t('Views') },
  { kind: 'play', label: t('Plays') },
  { kind: 'download', label: t('Downloads') },
  { kind: 'archive_download', label: t('In a ZIP') },
];

export function describeAccess(event: AccessEvent): string {
  switch (event.kind) {
    case 'view': return t('Viewed');
    case 'play': return t('Played');
    case 'download':
    case 'archive_download': {
      const zip = event.kind === 'archive_download';
      if (event.completed) return `${zip ? t('Downloaded in a ZIP') : t('Downloaded')} · ${formatBytes(event.bytes_sent)}`;
      const size = formatBytes(event.bytes_sent ?? 0);
      return zip ? t('Downloaded in a ZIP, stopped at :size', { size }) : t('Downloaded, stopped at :size', { size });
    }
  }
}

export function formatAccessTime(at: string): string {
  return new Date(at).toLocaleString(formatLocale(), { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}
