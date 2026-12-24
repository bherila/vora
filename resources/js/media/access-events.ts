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
  { kind: '', label: 'All' },
  { kind: 'view', label: 'Views' },
  { kind: 'play', label: 'Plays' },
  { kind: 'download', label: 'Downloads' },
  { kind: 'archive_download', label: 'In a ZIP' },
];

export function describeAccess(event: AccessEvent): string {
  switch (event.kind) {
    case 'view': return 'Viewed';
    case 'play': return 'Played';
    case 'download':
    case 'archive_download': {
      const how = event.kind === 'download' ? 'Downloaded' : 'Downloaded in a ZIP';
      if (event.completed) return `${how} · ${formatBytes(event.bytes_sent)}`;
      return `${how}, stopped at ${formatBytes(event.bytes_sent ?? 0)}`;
    }
  }
}

export function formatAccessTime(at: string): string {
  return new Date(at).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}
