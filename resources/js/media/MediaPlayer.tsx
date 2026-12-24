import { useEffect, useState } from 'react';

import { ProtectedImage } from '@/components/protected-image';
import { t } from '@/lib/i18n';
import { CroppedImage } from '@/media/CroppedImage';
import { HlsVideoPlayer } from '@/media/HlsVideoPlayer';
import { withLivePlayback } from '@/media/LivePhotoView';
import type { MediaItem, VideoChapter } from '@/media/types';
import type { VideoPlayback } from '@/media/videoPlayback';
import { parseFrameRate } from '@/media/videoTime';

interface MediaPlayerProps {
  item: MediaItem;
  className?: string;
  /** Receives the video playback controller while an HLS stream is attached. */
  onPlayback?: ((playback: VideoPlayback | null) => void) | undefined;
  /** WebVTT chapters track for the video, when it has chapters. */
  chaptersTrackSrc?: string | null | undefined;
  chapters?: readonly VideoChapter[] | undefined;
  /** Called once a photo's image has loaded or failed, e.g. to warm what comes next. */
  onImageSettled?: (() => void) | undefined;
}

/**
 * Renders a photo or video. Videos play the transcoded adaptive HLS stream via
 * the authenticated proxy (hls.js / native HLS). Original video files are never
 * used as a playback fallback.
 */
export function MediaPlayer({ item, className, onPlayback, chaptersTrackSrc = null, chapters, onImageSettled }: MediaPlayerProps) {
  const [hlsFailed, setHlsFailed] = useState(false);

  // Reset the HLS failure state when the item (or its readiness) changes.
  useEffect(() => {
    setHlsFailed(false);
  }, [item.id, item.video?.master_url]);

  if (item.upload_status !== 'ready') {
    return <p className="text-sm text-muted-foreground">{t('Upload in progress…')}</p>;
  }

  if (item.type === 'photo') {
    if (!item.url) {
      return <p className="text-sm text-muted-foreground">{t('Unavailable.')}</p>;
    }
    const alt = item.title || item.original_filename || t('Untitled media');
    const settled = onImageSettled ? { onLoad: onImageSettled, onError: onImageSettled } : {};
    const still = item.display_crop
      ? <CroppedImage src={item.url} fallbackSrc={item.url_fallback} alt={alt} crop={item.display_crop} className={className} {...settled} />
      : <ProtectedImage src={item.url} fallbackSrc={item.url_fallback} alt={alt} className={className} {...settled} />;
    return withLivePlayback(still, item.live, item.id);
  }

  // Video.
  const masterUrl = item.video?.master_url ?? null;

  if (masterUrl && !hlsFailed) {
    return (
      <HlsVideoPlayer
        src={masterUrl}
        className={className}
        onError={() => setHlsFailed(true)}
        onPlayback={onPlayback}
        frameRate={parseFrameRate(item.video_frame_rate)}
        chaptersTrackSrc={chaptersTrackSrc}
        chapters={chapters ?? item.chapters}
        thumbnailsUrl={item.video?.thumbnails_url}
      />
    );
  }

  if (item.under_review) {
    return <p className="text-sm text-muted-foreground">{t('This video is awaiting review. Playback preparation can begin after approval.')}</p>;
  }

  if (item.video?.status === 'processing') {
    return (
      <div className="flex flex-col items-center justify-center gap-2 rounded-lg border border-dashed border-border p-8 text-center">
        <p className="text-sm font-medium">{t('Video is still processing')}</p>
        <p className="max-w-md text-sm text-muted-foreground">
          {t('This video is being prepared for playback. It will become playable when processing finishes.')}
        </p>
      </div>
    );
  }

  return <p className="text-sm text-muted-foreground">{t('Unavailable.')}</p>;
}
