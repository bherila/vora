import { readInitialData } from '@/initialData';

/**
 * Whether an administrator exempted this account's own profile, gallery and
 * Library uploads from review, so finished uploads are shared at once. Event
 * uploads have their own exemption, sent with the Event settings. The server
 * decides on every upload; this only keeps the dialog's wording accurate.
 */
export function uploadsSkipReview(): boolean {
  return readInitialData<{ uploadsSkipReview?: boolean }>().uploadsSkipReview === true;
}
