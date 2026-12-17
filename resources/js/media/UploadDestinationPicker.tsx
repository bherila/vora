import {
  destinationValue,
  type MediaUploadDestination,
  parseDestinationValue,
  type UploadCollectionOption,
  type UploadEventOption,
} from '@/media/uploadDestination';

interface UploadDestinationPickerProps {
  destination: MediaUploadDestination;
  /** Whether the profile is a destination here. */
  profile: boolean;
  /** Null where Events are off; empty when the viewer can see none. */
  events: UploadEventOption[] | null;
  /** Null without Library storage. */
  collections: UploadCollectionOption[] | null;
  libraryName: string;
  disabled: boolean;
  onChange: (destination: MediaUploadDestination) => void;
}

/**
 * Where the files go: the profile, an Event, the Library outside any
 * collection, or one of the viewer's collections. Opened on Events or the
 * Library with nothing chosen, it shows a placeholder until the viewer picks.
 * Hidden when the current destination is the only one there is.
 */
export function UploadDestinationPicker({ destination, profile, events, collections, libraryName, disabled, onChange }: UploadDestinationPickerProps) {
  const value = destinationValue(destination);
  const values = [
    ...(profile ? ['profile'] : []),
    ...(events ?? []).map((event) => destinationValue({ kind: 'event', ulid: event.ulid })),
    ...(collections ? ['library', ...collections.map((collection) => destinationValue({ kind: 'collection', ulid: collection.ulid }))] : []),
  ];
  if (values.length === 1 && values[0] === value) return null;
  const chosen = values.includes(value);

  return (
    <label className="grid gap-1 text-sm font-medium">Upload to
      <select
        value={chosen ? value : ''}
        onChange={(event) => onChange(parseDestinationValue(event.target.value, destination))}
        disabled={disabled || values.length === 0}
        className="w-full rounded-md border border-input bg-background px-3 py-2 font-normal"
      >
        {!chosen && <option value="">{destination.kind === 'collection' ? `Choose a collection or ${unfiledLabel(libraryName)}` : 'Choose an event'}</option>}
        {profile && <option value="profile">Your profile</option>}
        {events && events.length > 0 && <optgroup label="Events">
          {events.map((event) => <option key={event.ulid} value={destinationValue({ kind: 'event', ulid: event.ulid })}>{event.name}</option>)}
        </optgroup>}
        {collections && <optgroup label={libraryName}>
          <option value="library">{unfiledLabel(libraryName)}</option>
          {collections.map((collection) => <option key={collection.ulid} value={destinationValue({ kind: 'collection', ulid: collection.ulid })}>{collection.name}</option>)}
        </optgroup>}
      </select>
    </label>
  );
}

/** The Library outside any collection, named as this installation names its Library. */
export function unfiledLabel(libraryName: string): string {
  return `${libraryName === 'Library' ? 'My Library' : libraryName} (no collection)`;
}
