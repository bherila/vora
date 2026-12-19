import { Check, ChevronDown, X } from 'lucide-react';
import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';

import { ProtectedImage } from '@/components/protected-image';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { eventError, type EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { cn } from '@/lib/utils';
import { CroppedImage } from '@/media/CroppedImage';
import { TagBadges } from '@/media/tags';
import { formatBytes, type PageMeta } from '@/media/types';

interface PhotoVersionsChooserProps {
  item: EventMediaItem;
  onChoose: (ulid: string) => void;
  disabled?: boolean;
  /** Which versions this viewer may take out of the group: their own, or any for an admin. */
  canRemove?: ((version: EventMediaItem) => boolean) | undefined;
  /** Start taking one version out of the group. The caller confirms it. */
  onRemove?: ((version: EventMediaItem) => void) | undefined;
  /** Changes after a removal, so the strip reloads its versions. */
  revision?: number;
}

interface VariantsResponse {
  data: EventMediaItem[];
  meta: PageMeta;
  preferred_ulid: string;
}

interface PhotoDetailsProps {
  item: EventMediaItem;
}

function photoFormat(item: EventMediaItem): string {
  if (item.mime_type === 'image/jpeg') return 'JPEG';
  return item.mime_type.replace(/^image\//, '').toUpperCase();
}

/** Describe presence only. Original metadata, including coordinates, stays in the file. */
export function PhotoDetails({ item }: PhotoDetailsProps) {
  const details = item.photo_details;
  const metadata = !details?.metadata_known ? 'Metadata not inspected' : [
    details.has_capture_time && 'Capture time',
    details.has_camera && 'Camera details',
    details.has_gps && 'Location metadata',
  ].filter(Boolean).join(' · ') || 'No capture, camera or location metadata detected';

  return <span className="grid gap-1 text-xs text-muted-foreground">
    <span>{photoFormat(item)} · {details?.width && details.height ? `${details.width} × ${details.height} pixels · ` : ''}{formatBytes(item.size_bytes)}</span>
    <span>{metadata}</span>
  </span>;
}

export function PhotoVersionsChooser(props: PhotoVersionsChooserProps) {
  const { item } = props;
  if (item.type !== 'photo' || !item.photo_versions || item.photo_versions.visible_count < 2) return null;
  return <VersionStrip key={`${item.ulid}:${props.revision ?? 0}`} {...props} />;
}

function VersionStrip({ item, onChoose, disabled = false, canRemove, onRemove }: PhotoVersionsChooserProps) {
  const strip = useRef<HTMLUListElement>(null);
  const [open, setOpen] = useState(false);
  const [removing, setRemoving] = useState(false);
  const [page, setPage] = useState(1);
  const [revision, setRevision] = useState(0);
  const [result, setResult] = useState<VariantsResponse | null>(null);
  const [error, setError] = useState('');
  const panelId = useId();

  useEffect(() => {
    let active = true;
    setError('');
    setResult(null);
    fetchWrapper.get(`/api/events/media/${encodeURIComponent(item.ulid)}/variants?page=${page}`)
      .then((response: VariantsResponse) => {
        if (!active) return;
        const lastPage = Math.max(1, response.meta.last_page);
        if (page > lastPage) {
          setPage(lastPage);
          return;
        }
        setResult(response);
      })
      .catch((error: unknown) => { if (active) setError(eventError(error)); });
    return () => { active = false; };
  }, [item.ulid, page, revision]);

  useLayoutEffect(() => {
    // Scroll only the strip. Moving the dialog would hide part of the photo.
    const list = strip.current;
    const current = list?.querySelector<HTMLElement>('[aria-current="true"]');
    if (list && current) list.scrollLeft = current.offsetLeft - (list.clientWidth - current.offsetWidth) / 2;
  }, [result]);

  if (error) return <div role="alert" className="flex flex-wrap items-center gap-2 text-sm text-destructive">
    <p>{error}</p>
    <Button type="button" variant="outline" size="sm" disabled={disabled} onClick={() => setRevision((value) => value + 1)}>Try versions again</Button>
  </div>;
  if (!result) return <p role="status" className="flex h-[4.5rem] items-center text-sm text-muted-foreground">Loading versions…</p>;
  if (result.meta.total < 2 || !result.data.length) return null;

  const versions: { variant: EventMediaItem; number: number | null }[] = result.data.map((variant, index) => ({
    variant, number: (result.meta.current_page - 1) * result.meta.per_page + index + 1,
  }));

  // A deep link or a selection from a later page can open off the first page.
  if (result.meta.last_page > 1 && !versions.some(({ variant }) => variant.ulid === item.ulid)) {
    versions.unshift({ variant: item, number: null });
  }
  const removable = (variant: EventMediaItem): boolean => !!onRemove && !!canRemove?.(variant);
  const canEdit = versions.some(({ variant }) => removable(variant));

  return <section className="grid min-w-0 grid-cols-[minmax(0,1fr)] gap-2 phone-landscape:px-4" aria-label="Photo versions">
    <div className="flex items-center gap-3">
      <ul ref={strip} className="relative flex min-w-0 flex-1 gap-2 overflow-x-auto overscroll-x-contain p-1">
        {versions.map(({ variant, number }) => {
          const current = variant.ulid === item.ulid;
          const label = `${number === null ? 'Viewing' : `View version ${number}`} · ${photoFormat(variant)} · ${variant.uploader.display_name}`;
          return <li key={variant.ulid} className="relative shrink-0">
            <button
              type="button"
              className={cn(
                'relative grid size-16 place-items-center rounded bg-muted text-xs font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
                current ? 'ring-2 ring-primary ring-offset-2 ring-offset-background' : 'cursor-pointer hover:ring-2 hover:ring-ring disabled:opacity-60',
              )}
              aria-label={label}
              title={variant.ulid === result.preferred_ulid ? `${label} · Preferred version` : label}
              aria-current={current ? 'true' : undefined}
              disabled={disabled || current}
              onClick={() => onChoose(variant.ulid)}
            >
              {variant.thumbnail_url ? (variant.display_crop
                ? <CroppedImage src={variant.thumbnail_url} fallbackSrc={variant.thumbnail_url_fallback} alt="" crop={variant.display_crop} fit="cover" loading="lazy" className="h-16 w-16 rounded" />
                : <ProtectedImage src={variant.thumbnail_url} fallbackSrc={variant.thumbnail_url_fallback} alt="" loading="lazy" className="h-16 w-16 rounded object-cover" />)
                : <span>{photoFormat(variant)}</span>}
              {number !== null && <span aria-hidden="true" className="absolute bottom-1 left-1 rounded bg-black/75 px-1 text-[11px] text-white">{number}</span>}
              {current && !(removing && removable(variant)) && <Check aria-hidden="true" className="absolute right-1 top-1 size-5 rounded-full bg-primary p-0.5 text-primary-foreground" />}
            </button>
            {removing && removable(variant) && <button
              type="button"
              className="absolute right-0 top-0 grid size-8 place-items-center rounded-full bg-destructive text-white shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring disabled:opacity-60"
              aria-label={`Remove ${number === null ? 'this version' : `version ${number}`} from the group · ${variant.uploader.display_name}`}
              disabled={disabled}
              onClick={() => onRemove?.(variant)}
            ><X aria-hidden="true" className="size-4" /></button>}
          </li>;
        })}
      </ul>
      <div className="grid justify-items-center gap-1">
        <span className="text-xs font-medium">{result.meta.total} versions</span>
        {canEdit && <Button type="button" variant={removing ? 'secondary' : 'ghost'} size="sm" aria-pressed={removing} disabled={disabled} onClick={() => setRemoving((value) => !value)}>
          {removing ? 'Done' : 'Remove…'}
        </Button>}
        <Button type="button" variant="ghost" size="sm" aria-expanded={open} aria-controls={panelId} disabled={disabled} onClick={() => setOpen((value) => !value)}>
          Details <ChevronDown aria-hidden="true" className={open ? 'rotate-180' : undefined} />
        </Button>
      </div>
    </div>
    {removing && <p className="text-xs text-muted-foreground">Choose a version to take out of this group. It gets its own card, and its original is kept.</p>}
    {result.meta.last_page > 1 && <nav aria-label="Version pages" className="flex flex-wrap items-center justify-between gap-2">
      <Button type="button" variant="outline" size="sm" disabled={disabled || page <= 1} onClick={() => setPage((value) => value - 1)}>Previous versions</Button>
      <span className="text-xs text-muted-foreground">Page {result.meta.current_page} of {result.meta.last_page}</span>
      <Button type="button" variant="outline" size="sm" disabled={disabled || !result.meta.has_more} onClick={() => setPage((value) => value + 1)}>More versions</Button>
    </nav>}
    {open && <div id={panelId}>
      <p className="mb-2 text-xs text-muted-foreground">Saving, favoriting and downloading apply to the version you are viewing.</p>
      <ul className="grid gap-2 sm:grid-cols-2">
        {versions.map(({ variant, number }) => <li key={variant.ulid} className="grid min-w-0 content-start gap-1 rounded border p-3">
          <span className="break-words text-sm font-medium">{number !== null && `${number} · `}{variant.uploader.display_name}</span>
          <span className="flex flex-wrap gap-1">
            {variant.ulid === result.preferred_ulid && <Badge variant="outline">Preferred version</Badge>}
            {variant.ulid === item.ulid && <Badge variant="secondary">Viewing</Badge>}
          </span>
          <TagBadges tags={variant.tags} />
          <PhotoDetails item={variant} />
        </li>)}
      </ul>
    </div>}
  </section>;
}
