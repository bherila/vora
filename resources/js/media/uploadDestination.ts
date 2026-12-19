import type { Audience } from '@/media/types';

/** A character the upload can be associated with (privacy is inherited from it). */
export interface CharacterOption {
  id: number;
  display_name: string;
  audience: Audience;
  audience_user_ids: number[];
}

/** What a profile upload can choose from: the owner's personas and their last interests. */
export interface ProfileUploadContext {
  characters: CharacterOption[];
  last_interest_ids: number[];
}

/**
 * Where the upload page sends files. `library` is the viewer's Library
 * outside any collection. A null ulid is an Event or a collection still to be
 * chosen: the page opened on Events or the Library with nothing selected, and
 * files upload privately until Submit. The server picks the starting
 * destination from the page's query (MediaUploadPageController).
 */
export type MediaUploadDestination =
  | { kind: 'profile' }
  | { kind: 'event'; ulid: string | null }
  | { kind: 'collection'; ulid: string | null }
  | { kind: 'library' };

/**
 * What the viewer's uploads to an Event must have been taken within
 * (App\Services\Events\EventCaptureWindow::forViewer), margin included.
 */
export interface EventCaptureWindow {
  from: string;
  to: string;
  hours: number;
  /** The Event's dates and margin in its time zone, e.g. "Dec 18–19, 2026, with 3 hours either side". */
  description: string;
}

/** The server's `code` when an Event refuses a file taken outside its capture window. */
export const OUTSIDE_CAPTURE_WINDOW = 'outside_capture_window';

/** An Event the viewer can see, and so upload to. */
export interface UploadEventOption {
  ulid: string;
  name: string;
  visibility: 'everyone' | 'specific';
  /** Null when the viewer's capture times are not checked. */
  capture_window?: EventCaptureWindow | null;
}

/** One of the viewer's own Library collections. */
export interface UploadCollectionOption {
  ulid: string;
  name: string;
  /** Whether anyone else is a member, so they see new uploads. */
  shared: boolean;
}

/** The destination as a single select value; '' is an Event or collection still to choose. */
export function destinationValue(destination: MediaUploadDestination): string {
  switch (destination.kind) {
    case 'profile': return 'profile';
    case 'library': return 'library';
    case 'event': return destination.ulid === null ? '' : `event:${destination.ulid}`;
    case 'collection': return destination.ulid === null ? '' : `collection:${destination.ulid}`;
  }
}

/** A select value back to its destination; '' (the placeholder) keeps the current kind's choice open. */
export function parseDestinationValue(value: string, current: MediaUploadDestination): MediaUploadDestination {
  if (value === 'profile') return { kind: 'profile' };
  if (value === 'library') return { kind: 'library' };
  if (value.startsWith('collection:')) return { kind: 'collection', ulid: value.slice('collection:'.length) };
  if (value.startsWith('event:')) return { kind: 'event', ulid: value.slice('event:'.length) };
  return current.kind === 'collection' ? { kind: 'collection', ulid: null } : { kind: 'event', ulid: null };
}

/** The upload page URL that opens on this destination, keeping the rest of the query (such as `from`). */
export function destinationUrl(destination: MediaUploadDestination, current: string): string {
  const url = new URL(current, 'https://vora.invalid');
  for (const key of ['to', 'event', 'collection']) url.searchParams.delete(key);
  switch (destination.kind) {
    case 'profile': break;
    case 'library': url.searchParams.set('to', 'my-library'); break;
    case 'event':
      if (destination.ulid === null) url.searchParams.set('to', 'event');
      else url.searchParams.set('event', destination.ulid);
      break;
    case 'collection':
      if (destination.ulid === null) url.searchParams.set('to', 'library');
      else url.searchParams.set('collection', destination.ulid);
      break;
  }

  return `/upload${url.search}`;
}
