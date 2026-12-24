import type { Audience } from '@/lib/audience';
import { formatNumber, t } from '@/lib/i18n';
import type { BorderCrop } from '@/media/CroppedImage';
import { uploadMimeType } from '@/media/fileTypes';

export type { Audience };
export type MediaTypeValue = 'photo' | 'video';

export function mediaTypeLabel(type: MediaTypeValue): string {
  return type === 'video' ? t('Video') : t('Photo');
}

export type MediaPurposeValue = 'gallery' | 'profile_picture' | 'library' | 'event';
export type ModerationStatusValue = 'pending' | 'approved' | 'rejected' | 'hidden' | 'requested';

export interface VideoStatus {
  status: 'processing' | 'ready' | 'not_applicable';
  /** App-relative URL of the HLS playback proxy master playlist when ready. */
  master_url: string | null;
  thumbnails_url?: string | null;
}

/** A Live Photo's motion clip (docs/media/live-photos.md); null on every other item. */
export interface LiveStatus {
  status: 'processing' | 'ready';
  /** App-relative URL of the clip's HLS master playlist when ready. */
  master_url: string | null;
  duration_ms: number | null;
}

/** A saved frame of a video (docs/media/video-annotations.md). */
export interface VideoMoment {
  ulid: string;
  /** Floor of the frame's playback time; seek to time_ms + 1 to show it. */
  time_ms: number;
  caption: string | null;
  visibility: 'shared' | 'private';
  frame_status: 'pending' | 'ready' | 'failed';
  is_mine: boolean;
  can_edit: boolean;
  can_delete: boolean;
  can_use_as_cover: boolean;
  /** A moment from another authorized copy of this video. */
  from_copy: boolean;
  can_report: boolean;
  author: { id: number | null; display_name: string; avatar_url: string | null; avatar_crop?: BorderCrop | null } | null;
  /** Same-origin routes; null when this viewer has no image for it yet. */
  image: { full_url: string; thumb_url: string; provisional: boolean } | null;
  created_at: string | null;
}

/** A suggested chapter start from the transcoder's scene analysis. */
export interface SceneSuggestion {
  /** Floor of the playback time of the first frame of the new shot. */
  ms: number;
  kind: 'cut' | 'black';
  score: number;
  thumbnail_url: string | null;
}

/** A named start time within a video. */
export interface VideoChapter {
  start_ms: number;
  title: string;
}

export interface MediaInterest {
  id: number;
  name: string;
}

export interface MediaCharacter {
  id: number;
  display_name: string;
}

/** The versions an Explore card stands for, counted among those the viewer can see. */
export interface MediaVersions {
  /** Versions, this card's included. */
  count: number;
  /** When an admin turned bylines on: who shared the best of them, each named as a byline is. */
  uploaders?: MediaByline[];
}

export interface MediaByline {
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  href: string;
  is_self: boolean;
}

export interface EditableMedia {
  title: string | null;
  character_id: number | null;
  audience: Audience;
  audience_user_ids: number[];
  discoverable: boolean;
  characters: MediaCharacter[];
}

export interface PageMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  has_more: boolean;
  /** Owner listing only: how many items each "who can see it" choice would list. */
  audience_counts?: Record<'only_me' | 'specific' | 'mutuals' | 'followers' | 'everyone', number>;
  /**
   * Owner listing with `sharing_counts=1` (the Privacy check): Everyone split by
   * Explore listing, items with an active public link, items awaiting review,
   * and uploads not submitted yet (also counted in review until approved).
   */
  sharing_counts?: Record<'explore' | 'unlisted' | 'public_link' | 'in_review', number> & { not_submitted?: number };
}

export interface PagedResponse<T> {
  data: T[];
  meta?: PageMeta;
}

/** What only the uploader sees about their own upload. */
export interface UploaderOnlyFacts {
  /** Where the file sat in the folder they chose, when it came from one. */
  source_path: string | null;
  /** The capture time as the browser read it (often without an offset); null for Event media, which shows `taken_at`. */
  captured_at: string | null;
}

/** This viewer hid the item from their own view; nobody else is affected. */
export interface ViewerHidden {
  /** Names the hide, to undo it. */
  ulid: string;
  /** Every version of the photo, not only this one. */
  whole_photo: boolean;
}

export interface MediaItem {
  id: number;
  ulid: string;
  character_id: number | null;
  type: MediaTypeValue;
  purpose: MediaPurposeValue;
  title: string | null;
  /** Owner/admin responses only; visitor payloads deliberately omit it. */
  original_filename?: string;
  mime_type: string;
  size_bytes: number | null;
  audience: Audience;
  discoverable: boolean;
  upload_status: string;
  /** Owner-only signal that the item isn't visible to others yet (awaiting review). */
  under_review?: boolean;
  gallery_hidden?: boolean;
  review_requested?: boolean;
  /** Owner only: false for an upload that is still private until its owner submits it. */
  submitted?: boolean;
  submitted_at?: string | null;
  /** Only when the viewer uploaded it; never for an admin, visitor or persona surface. */
  uploader_only?: UploaderOnlyFacts;
  /** Owner listing only: how many people a Specific-people item is shared with (0 = only you). */
  audience_member_count?: number;
  /** Owner listing only: unrevoked, unexpired public share links to this item. */
  active_share_link_count?: number;
  url: string | null;
  /** Signed URL of the small JPEG thumbnail/poster, when one was generated. */
  thumbnail_url: string | null;
  /** Authorized same-origin retry routes for an expired direct storage URL. */
  url_fallback?: string | null;
  thumbnail_url_fallback?: string | null;
  video: VideoStatus | null;
  /** Present on Live Photos: the still's motion clip. */
  live?: LiveStatus | null;
  /** The original's 4K / high-frame-rate facts; null until read or for photos. */
  video_quality?: VideoQuality | null;
  /**
   * The picture inside the photo's solid border, shown instead of the whole
   * image when photo borders are on; null (or absent) shows the whole image.
   */
  display_crop?: BorderCrop | null;
  interests: MediaInterest[];
  character: MediaCharacter | null;
  /**
   * Explore only, when an admin turned bylines on: who shared the item. A
   * persona's media names the persona, never the account behind it.
   */
  byline?: MediaByline | null;
  /**
   * Explore only: present when the card stands for more than one version of a
   * photo (copies from different uploaders) that this viewer can see.
   */
  versions?: MediaVersions | null;
  created_at: string | null;
  /** Present only on the single-media view: whether the current viewer saved it. */
  favorited?: boolean;
  can_save_to_library?: boolean;
  library_item_ulid?: string | null;
  /** Present on the single-media view: how many users have saved this item. */
  favorite_count?: number;
  /** Present on the single-media view: the uploader, for the profile frame. */
  owner?: MediaOwner | null;
  /** Present on the single-media view: whether the viewer may report this item. */
  can_report?: boolean;
  /** Present on the single-media view: whether the viewer may hide this item from their own view. */
  can_hide?: boolean;
  /** On an item's own page: set when the viewer hid it. Not an admin's restriction (gallery_hidden). */
  viewer_hidden?: ViewerHidden | null;
  /** Present on the single-media view: public share links the viewer may create or manage. */
  share_links?: { can_create: boolean; available: boolean };
  /** Videos on the single-media view: chapters in playback order. */
  chapters?: VideoChapter[];
  /** Videos on the single-media view: whether the viewer may edit chapters (the uploader). */
  can_edit_chapters?: boolean;
  /** Videos on the single-media view: the WebVTT chapters track. */
  chapters_vtt_url?: string;
  /** Videos: duration from the transcoder, when known; also labels grid tiles. */
  video_duration_ms?: number | null;
  /** Videos on the single-media view: exact frame rate such as `30000/1001`, when known. */
  video_frame_rate?: string | null;
  /** Owner-management shape; its absence is the visitor authorization boundary. */
  editable?: EditableMedia;
  canonical_post?: { id: number; ulid: string; comment_count: number } | null;
}

/** The uploader of a single media item, used to frame the detail page. */
export interface MediaOwner {
  /** Null when a Separate persona is the deliberate public attribution. */
  id: number | null;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
  /** Profile URL (/me for the owner, /users/{id} otherwise). */
  href: string;
  is_self: boolean;
}

/** Selected media-type filter for a listing. 'all' applies no type constraint. */
export type MediaTypeFilter = 'all' | MediaTypeValue;

/** Admin list responses additionally carry the internal review state. */
export interface AdminMediaItem extends MediaItem {
  original_filename: string;
  moderation_status: ModerationStatusValue;
  moderation_notes: string | null;
  moderated_at: string | null;
  moderated_by_user_id: number | null;
  download_url: string | null;
  /**
   * The ≤2048px display copy viewers load instead of the original, when the
   * photo has one. Reviewed alongside the original: it is what people see.
   */
  display_url?: string | null;
  /** Sent back on approval so a stale review page cannot publish other bytes. */
  review_version: string;
  /** Admin-only dedup signals. */
  file_hash: string | null;
  duplicate_of_media_id: number | null;
  /**
   * The picture inside a photo's solid border when one was detected
   * (MEDIA_PHOTO_BORDERS detect or on), otherwise null.
   */
  border_crop?: BorderCrop | null;
  /** An admin chose to show this photo whole despite its border. */
  border_ignored?: boolean;
  cross_account_duplicates?: {
    other_account_count: number;
    match_count: number;
    matches: {
      media_id: number;
      media_href: string;
      account_id: number;
      account_name: string | null;
      account_email: string | null;
      account_href: string;
      distance: number;
    }[];
  };
  user: { id: number | null; name: string | null; email: string | null };
}

export function mediaTypeForFile(file: File): MediaTypeValue | null {
  const type = uploadMimeType(file);
  if (type.startsWith('image/')) {
    return 'photo';
  }
  if (type.startsWith('video/')) {
    return 'video';
  }
  return null;
}

/** The original video's display size and rounded frame rate, with the badge decisions made server-side. */
export interface VideoQuality {
  width: number | null;
  height: number | null;
  fps: number | null;
  uhd: boolean;
  high_frame_rate: boolean;
}

function fixed(value: number, digits: number): string {
  return formatNumber(value, { minimumFractionDigits: digits, maximumFractionDigits: digits, useGrouping: false });
}

export function formatBytes(bytes: number | null): string {
  if (bytes === null) {
    return '—';
  }
  if (bytes >= 1024 ** 3) {
    return t(':size GB', { size: fixed(bytes / 1024 ** 3, 2) });
  }
  if (bytes >= 1024 ** 2) {
    return t(':size MB', { size: fixed(bytes / 1024 ** 2, 2) });
  }
  if (bytes >= 1024) {
    return t(':size KB', { size: fixed(bytes / 1024, 1) });
  }
  return t(':size B', { size: bytes });
}
