import { t } from '@/lib/i18n';
import { formatBytes, type MediaItem, type VideoQuality } from '@/media/types';

/** "4K" and "60 fps", as separate labels, for a video's original file. */
export function videoQualityLabels(quality: VideoQuality | null | undefined): string[] {
  if (!quality) return [];
  const labels: string[] = [];
  if (quality.uhd) labels.push('4K');
  if (quality.high_frame_rate && quality.fps !== null) labels.push(t(':rate fps', { rate: quality.fps }));
  return labels;
}

/** Separate 4K and high-frame-rate badges; nothing for other videos. */
export function VideoQualityBadges({ quality, overlay = false }: { quality: VideoQuality | null | undefined; overlay?: boolean }) {
  const labels = videoQualityLabels(quality);
  if (labels.length === 0) return null;
  const badge = overlay ? 'rounded bg-black/65 px-1 py-0.5 text-[11px] font-semibold text-white' : 'rounded border px-1.5 py-0.5 text-xs font-semibold';
  // Top-left on tiles: the selection checkbox owns the top-right corner.
  return <span className={overlay ? 'pointer-events-none absolute left-1 top-1 flex gap-0.5' : 'inline-flex gap-1 align-middle'}>
    {labels.map((label) => <span key={label} className={badge} aria-hidden="true">{label}</span>)}
    <span className="sr-only">{t('Original: :labels', { labels: labels.join(', ') })}</span>
  </span>;
}

/**
 * "Download original (4K · 60 fps · 1.20 GB)", "Download original (photo and
 * Live video)" for a Live Photo's two-file download, or "Download".
 */
export function originalDownloadLabel(item: Pick<MediaItem, 'type' | 'size_bytes'> & { video_quality?: VideoQuality | null; live?: MediaItem['live'] }): string {
  if (item.live) return t('Download original (photo and Live video)');
  const details = [...videoQualityLabels(item.video_quality), ...(item.type === 'video' && item.size_bytes ? [formatBytes(item.size_bytes)] : [])];
  return details.length === 0 ? t('Download') : t('Download original (:details)', { details: details.join(' · ') });
}
