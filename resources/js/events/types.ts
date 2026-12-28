import { t } from '@/lib/i18n';
import type { BorderCrop } from '@/media/CroppedImage';
import type { MediaTag } from '@/media/tags';
import type { MediaItem, ViewerHidden } from '@/media/types';
import type { EventCaptureWindow } from '@/media/uploadDestination';

export type OriginalDownloads = 'everyone' | 'owners_and_organizers';
export type OriginalDownloadOverride = 'inherit' | 'allow' | 'block';

export interface EventAttendee {
  chat_id?: string;
  id: number;
  display_name: string;
  avatar_url?: string | null;
  avatar_crop?: BorderCrop | null;
}

export interface EventProfile {
  ulid: string;
  name: string;
  description: string | null;
  visibility: 'everyone' | 'specific';
  timezone: string;
  starts_at: string | null;
  ends_at: string | null;
  /** Whether this viewer looks after it: administrators and the Event's hosts. */
  can_manage: boolean;
  /** Whether this viewer may change the Event itself; administrators only. */
  can_edit: boolean;
  /** Who may download originals unless an uploader overrides it per item. */
  original_downloads: OriginalDownloads;
  discussions_enabled?: boolean;
  member_ids?: number[];
  member_count?: number;
  /** Admins only: the members who are hosts. */
  host_ids?: number[];
  /** Admins only: the capture-time rule's margin in hours, or null when it is off. */
  capture_window_hours?: number | null;
  /** What this viewer's uploads must have been taken within; null when nothing is checked. */
  capture_window?: EventCaptureWindow | null;
}

export interface EventSettings {
  featured_curators: EventAttendee[];
  is_admin: boolean;
  viewer_id: number;
  uploads_require_review?: boolean;
  /** Administrators, and hosts of at least one Event. */
  can_review: boolean;
  /** Finished uploads awaiting review in the Events this viewer reviews; null for everyone else. */
  pending_review_count?: number | null;
}

/** Counts anyone who can see an item may read; names are for admins only. */
export interface MediaStats {
  views: number;
  downloads: number;
}

export interface EventMediaItem extends MediaItem {
  tags?: MediaTag[];
  event: { ulid: string; name: string; timezone?: string; original_downloads?: OriginalDownloads } | null;
  /** Device capture time, when the upload reported one. */
  taken_at?: string | null;
  /** The gallery's ordering time: capture time, else upload time. */
  gallery_at?: string | null;
  uploader: { id: number; display_name: string };
  owned: boolean;
  discussion_count?: number | null;
  /** Null when this viewer may not download the original. */
  download_url: string | null;
  /** The uploader's per-item download setting; present on their own items only. */
  original_download?: OriginalDownloadOverride | null;
  favorited: boolean;
  /** Whether an organizer pinned it to the top of its own Event. */
  pinned?: boolean;
  photo_versions?: { visible_count: number; preferred_ulid: string; is_preferred: boolean } | null;
  /** Present for admins and the Event's hosts on finished uploads awaiting review. */
  review?: { pending: true; /** Where this viewer's decision goes. */ review_url: string; /** Whether rejecting also rejects other uploads of the same original. */ rejects_copies: boolean; batch_original_url?: string | null; review_version: string; preparing?: boolean; requires_original_check: boolean; original_url: string | null; original_size_bytes: number | null; original_filename: string; display_url?: string | null } | null;
  photo_details?: { width: number | null; height: number | null; metadata_known: boolean; has_gps: boolean; has_capture_time: boolean; has_camera: boolean } | null;
  /** On the item's own details: set when this viewer hid it, with a version still in view, if any. */
  viewer_hidden?: (ViewerHidden & { next_ulid?: string | null }) | null;
  /** On the item's own details: versions of this photo the viewer hid. */
  hidden_version_count?: number;
  /** Views and downloads by people other than the uploader; on the item's own details. */
  stats?: MediaStats;
}

export function eventError(error: unknown): string {
  return error instanceof Error ? error.message : typeof error === 'string' ? error : t('The request could not be completed.');
}
