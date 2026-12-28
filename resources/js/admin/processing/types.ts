/** What GET /api/admin/media/processing answers (App\Services\Media\VideoQueue and PhotoCopies). */

export interface WorkerState {
  /** `unknown`: it has written no status file. */
  state: 'working' | 'stopped' | 'unknown';
  seen_at: string | null;
}

export interface Uploaded {
  id: number;
  /** From a private chat, so without a name, a link or a picture. */
  private: boolean;
  name: string | null;
  url: string | null;
  uploader: string | null;
  event: string | null;
  thumbnail_url: string | null;
  size_bytes: number | null;
}

export type FailureReason = 'incomplete' | 'no_video' | 'too_long' | 'too_slow' | 'unreadable' | 'unknown';

export type VideoState =
  | 'failed' | 'stuck' | 'copy_stuck'
  | 'encoding' | 'cloud'
  | 'copying' | 'retrying' | 'waiting' | 'cloud_waiting' | 'cloud_interrupted' | 'cloud_finishing';

interface VideoItem extends Uploaded {
  /** The clip of a Live Photo, not a video of its own. */
  clip: boolean;
  extension: string;
  duration_ms: number | null;
  width: number | null;
  height: number | null;
  fps: number | null;
  uploaded_at: string | null;
}

export interface QueuedVideo extends VideoItem {
  state: VideoState;
  /** When its encoding, or its cloud job, started. */
  since: string | null;
  failure: { reason: FailureReason; error: string; attempts: number; failed_at: string | null; version: string } | null;
}

export interface ReadyVideo extends VideoItem {
  ready_at: string | null;
}

export interface Section<T> {
  total: number;
  items: T[];
}

export interface VideosStatus {
  configured: boolean;
  /** When the transcoder's files were last read. */
  read_at: string | null;
  read_failed: boolean;
  worker: WorkerState;
  max_attempts: number;
  usual_wait_seconds: number | null;
  needs_you: number;
  attention: Section<QueuedVideo>;
  encoding: Section<QueuedVideo>;
  waiting: Section<QueuedVideo>;
  ready: Section<ReadyVideo>;
}

export interface PhotosStatus {
  needs_you: number;
  missing: number;
  /** When storage was last looked through to the end. */
  checked_at: string | null;
  /** Null when this site has no image worker. */
  duplicates: { waiting: number; oldest_at: string | null; worker: WorkerState } | null;
}

export interface ProcessingStatus {
  now: string;
  videos: VideosStatus;
  photos: PhotosStatus;
}
