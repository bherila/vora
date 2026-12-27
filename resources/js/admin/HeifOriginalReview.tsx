import { useEffect, useRef, useState } from 'react';

import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { prepareHeifPreview } from '@/media/heifPhoto';
import { type AdminMediaItem } from '@/media/types';
import { safeHttpsUrl, safeLocalBlobUrl } from '@/security/dom-url';

interface HeifOriginalReviewProps {
  /** The admin queue and the Event viewer both supply the signed original and its stored size. */
  item: Pick<AdminMediaItem, 'download_url' | 'url' | 'size_bytes' | 'original_filename' | 'mime_type'>;
  onVerified: () => void;
  automatic?: boolean;
}

const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

/**
 * The signed original's URL, if it may be fetched: HTTPS, or HTTP loopback object storage
 * when the page itself is on a loopback host (disposable staging, served over HTTP or HTTPS).
 * A deployed page never accepts plain HTTP.
 */
export function originalUrl(value: string | null, page: Pick<Location, 'hostname'> = window.location): string | null {
  const https = safeHttpsUrl(value);
  if (https !== null) return https;
  if (value === null || !LOOPBACK_HOSTS.includes(page.hostname)) return null;
  try {
    const url = new URL(value);
    return url.protocol === 'http:' && LOOPBACK_HOSTS.includes(url.hostname) ? url.href : null;
  } catch { return null; }
}

async function originalBlob(response: Response, limit: number): Promise<Blob> {
  if (!response.ok) throw new Error(t('Could not fetch the original. Refresh the review queue and try again.'));
  const length = Number(response.headers.get('Content-Length'));
  if (length > limit) throw new Error(t('The original exceeds the photo review size limit.'));
  if (response.body === null) {
    const blob = await response.blob();
    if (blob.size > limit) throw new Error(t('The original exceeds the photo review size limit.'));
    return blob;
  }
  const reader = response.body.getReader();
  const chunks: Uint8Array<ArrayBuffer>[] = [];
  let size = 0;
  try {
    for (;;) {
      const result = await reader.read();
      if (result.done) break;
      size += result.value.byteLength;
      if (size > limit) throw new Error(t('The original exceeds the photo review size limit.'));
      chunks.push(new Uint8Array(result.value));
    }
  } finally { await reader.cancel(); reader.releaseLock(); }
  return new Blob(chunks);
}

let previousOriginalCheck: Promise<void> = Promise.resolve();

/** Decode stored original bytes independently of the uploader-supplied preview. */
async function decodeOriginal(item: HeifOriginalReviewProps['item'], signal: AbortSignal): Promise<Blob> {
  const url = originalUrl(item.download_url);
  if (url === null) throw new Error(t('The original is unavailable. Refresh the review queue and try again.'));
  let release = (): void => {};
  const previous = previousOriginalCheck;
  previousOriginalCheck = new Promise<void>((resolve) => { release = resolve; });
  try {
    await previous;
    signal.throwIfAborted();
    const response = await fetch(url, { signal, credentials: 'omit', cache: 'no-store' });
    const source = await originalBlob(response, Math.min(item.size_bytes ?? 25 * 1024 * 1024, 25 * 1024 * 1024));
    if (item.size_bytes !== null && source.size !== item.size_bytes) throw new Error(t('The original changed. Refresh the review queue and try again.'));
    const jpeg = await prepareHeifPreview(new File([source], item.original_filename, { type: item.mime_type }), signal);
    signal.throwIfAborted();
    return jpeg;
  } finally { release(); }
}

/** Mounted for a single review version. Signed URL refreshes must not restart a decode. */
export function StoredHeifImage({ item, onVerified, onFailed, alt, className }: Omit<HeifOriginalReviewProps, 'automatic'> & {
  onFailed: (message: string) => void;
  alt: string;
  className: string;
}) {
  const [source] = useState(item);
  const [preview, setPreview] = useState<string | null>(null);
  const failure = useRef(onFailed);
  useEffect(() => { failure.current = onFailed; }, [onFailed]);
  useEffect(() => {
    const controller = new AbortController();
    let raw: string | null = null;
    void decodeOriginal(source, controller.signal).then((jpeg) => {
      if (controller.signal.aborted) return;
      raw = URL.createObjectURL(jpeg);
      const safe = safeLocalBlobUrl(raw);
      if (!safe) throw new Error(t('Could not display the original photo.'));
      setPreview(safe);
    }).catch((error: unknown) => {
      if (!controller.signal.aborted) failure.current(error instanceof Error ? error.message : t('Could not check the original.'));
    });
    return () => {
      controller.abort();
      if (raw !== null) URL.revokeObjectURL(raw);
    };
  }, [source]);
  return preview && <ProtectedImage src={preview} alt={alt} className={className} onLoad={onVerified}
    onError={() => onFailed(t('Could not display the original photo. Refresh and try again.'))} />;
}

export function HeifOriginalReview({ item, onVerified, automatic = false }: HeifOriginalReviewProps) {
  const [started, setStarted] = useState(automatic);
  const [checked, setChecked] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const failed = (message: string): void => { setError(message); setStarted(false); };
  return <div className="grid gap-2 p-3">
    <p className="text-xs font-medium">{t('Uploader preview — check the original file before approving.')}</p>
    {item.url && <ProtectedImage src={item.url} alt={t('Uploader-supplied HEIC/HEIF preview')} className="max-h-40 w-full object-contain" />}
    <Button type="button" size="sm" variant="outline" onClick={() => { setError(null); setStarted(true); }} disabled={started}>
      {checked ? t('Original checked') : started ? t('Checking original…') : t('Check original')}
    </Button>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    {started && <div className="grid gap-1">{checked && <p className="text-xs font-medium">{t('Original file decoded here — review this image before approving.')}</p>}
      <StoredHeifImage item={item} alt={t('Verified preview decoded from the stored original')} className="max-h-64 w-full object-contain"
        onVerified={() => { setChecked(true); onVerified(); }} onFailed={failed} />
    </div>}
  </div>;
}
