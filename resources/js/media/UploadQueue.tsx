import { useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t } from '@/lib/i18n';
import { heifMimeType } from '@/media/heifPhoto';
import { mediaTypeForFile } from '@/media/types';
import { type UploadReservation } from '@/media/uploadMediaFile';
import { safeLocalBlobUrl } from '@/security/dom-url';

export interface QueuedUpload {
  id: number;
  file: File;
  displayPath: string;
  /** A Live Photo's clip, uploaded with the still as one item. */
  liveClip?: { file: File; contentId: string | null } | undefined;
  title: string;
  status: 'queued' | 'preparing' | 'uploading' | 'completed' | 'failed' | 'canceled';
  progress: number;
  error: string | null;
  reservation: UploadReservation | null;
}

interface UploadQueueProps {
  items: QueuedUpload[];
  locked: boolean;
  busy: boolean;
  onRemove: (id: number) => void;
  onTitleChange: (id: number, title: string) => void;
}

interface FilePreviewProps {
  file: File;
}

function FilePreview({ file }: FilePreviewProps) {
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    if (heifMimeType(file) !== null) return;
    if (typeof URL.createObjectURL !== 'function' || mediaTypeForFile(file) === null) return;
    const preview = URL.createObjectURL(file);
    setUrl(safeLocalBlobUrl(preview));
    return () => URL.revokeObjectURL(preview);
  }, [file]);

  const type = mediaTypeForFile(file);
  if (heifMimeType(file) !== null) return <div role="img" aria-label={t('HEIC/HEIF photo :name; preview prepared during upload', { name: file.name })} className="flex size-16 shrink-0 items-center justify-center rounded-md bg-muted p-1 text-center text-xs text-muted-foreground">{t('HEIC/HEIF photo')}</div>;
  return <div className="flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-md bg-muted text-xs text-muted-foreground">
    {url === null ? (type === 'video' ? t('Video') : type === 'photo' ? t('Photo') : t('File')) : type === 'video'
      ? <video src={url} muted playsInline preload="metadata" aria-label={t('Preview of :name', { name: file.name })} className="size-full object-cover" />
      : <img src={url} alt={t('Preview of :name', { name: file.name })} loading="lazy" decoding="async" className="size-full object-cover" />}
  </div>;
}

function statusLabel(item: QueuedUpload): string {
  switch (item.status) {
    case 'queued': return t('Waiting');
    case 'preparing': return t('Preparing · :progress%', { progress: Math.round(item.progress) });
    case 'uploading': return t('Uploading · :progress%', { progress: Math.round(item.progress) });
    case 'completed': return t('Uploaded');
    case 'failed': return t('Failed');
    case 'canceled': return t('Canceled');
  }
}

/** Local previews are revoked as soon as their queue row leaves the dialog. */
export function UploadQueue({ items, locked, busy, onRemove, onTitleChange }: UploadQueueProps) {
  return <ol aria-label={t('Selected uploads')} className="grid min-w-0 grid-cols-1 max-h-64 gap-3 overflow-y-auto rounded-md border p-3">
    {items.map((item) => <li key={item.id} className="flex min-w-0 items-start gap-3" aria-label={item.displayPath}>
      <FilePreview file={item.file} />
      <div className="grid min-w-0 flex-1 grid-cols-1 gap-1">
        <div className="flex min-w-0 items-center justify-between gap-2"><p className="min-w-0 flex-1 truncate text-sm font-medium" title={item.displayPath}>{item.displayPath}{item.liveClip && <span className="ml-2 rounded border px-1 py-0.5 text-[10px] font-semibold tracking-wide" title={t('With its Live clip :name', { name: item.liveClip.file.name })}>{t('LIVE')}</span>}</p>
          {item.status !== 'completed' && <Button type="button" size="sm" variant="outline" className="shrink-0" aria-label={t('Remove :display_path', { display_path: item.displayPath })} disabled={busy} onClick={() => onRemove(item.id)}>{t('Remove')}</Button>}
        </div>
        <p className="text-xs text-muted-foreground">{statusLabel(item)}</p>
        {['preparing', 'uploading'].includes(item.status) && <progress value={item.progress} max={100} aria-label={t('Progress for :display_path', { display_path: item.displayPath })} className="h-2 w-full" />}
        {item.error && <p role="alert" className="break-words text-xs text-destructive">{item.error}</p>}
        <details open={items.length === 1}>
          <summary className="cursor-pointer text-xs text-muted-foreground">{t('Edit title (optional)')}</summary>
          <Input value={item.title} aria-label={t('Title for :display_path', { display_path: item.displayPath })} placeholder={t('Title (optional)')} maxLength={255} disabled={locked}
            onChange={(event) => onTitleChange(item.id, event.target.value)} className="mt-1" />
        </details>
      </div>
    </li>)}
  </ol>;
}
