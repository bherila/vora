import { t } from '@/lib/i18n';
import type { MediaItem } from '@/media/types';

export interface AccountStorageUsage {
  active_bytes: number;
  uploaded_bytes: number;
  saved_bytes: number;
  retained_bytes: number;
  total_bytes: number;
  active_file_count: number;
  retained_file_count: number;
  unknown_size_file_count: number;
  active_unknown_size_file_count: number;
  limit_bytes: number | null;
  reserved_bytes: number;
  used_bytes: number;
  remaining_bytes: number | null;
  over_limit: boolean;
  warning: 'near_limit' | 'limit_reached' | 'unknown_size' | null;
}

export const EMPTY_STORAGE_USAGE: AccountStorageUsage = {
  active_bytes: 0, uploaded_bytes: 0, saved_bytes: 0, retained_bytes: 0,
  total_bytes: 0, active_file_count: 0, retained_file_count: 0, unknown_size_file_count: 0,
  active_unknown_size_file_count: 0, limit_bytes: null, reserved_bytes: 0, used_bytes: 0,
  remaining_bytes: null, over_limit: false, warning: null,
};

export interface LibraryPersona {
  ulid: string;
  display_name: string;
  href?: string;
}

export interface LibraryCollection {
  ulid: string;
  name: string;
  description: string | null;
  owned: boolean;
  member_ids: number[];
  related_persona: LibraryPersona | null;
  related_persona_unavailable: boolean;
}

export interface LibraryItem {
  ulid: string;
  title: string | null;
  body: string | null;
  source: 'upload' | 'saved' | 'note';
  owned: boolean;
  available: boolean;
  /** The original can be downloaded (a saved Event item's uploader may stop it). */
  downloadable: boolean;
  member_ids: number[];
  collection_ulids: string[];
  media: MediaItem | null;
  created_at: string | null;
}

export function libraryError(error: unknown): string {
  return typeof error === 'string' ? error : error instanceof Error ? error.message : t('Request failed. Please try again.');
}
