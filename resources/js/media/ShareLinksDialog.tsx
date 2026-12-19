import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { fetchWrapper } from '@/fetchWrapper';

export interface ShareLink {
  ulid: string;
  /** Only for the link's creator, while it still works. */
  url: string | null;
  expires_at: string;
  revoked_at: string | null;
  active: boolean;
  include_live?: boolean;
  include_preview?: boolean;
  view_count: number;
  last_viewed_at: string | null;
  created_at: string | null;
  created_by: { display_name: string; is_self: boolean };
}

interface ShareLinksMeta {
  can_create: boolean;
  can_include_live?: boolean;
  can_include_preview?: boolean;
  expiry_days: number[];
  default_expiry_days: number;
}

interface ShareLinksDialogProps {
  mediaUlid: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

function errorText(error: unknown): string {
  return typeof error === 'string' ? error : error instanceof Error ? error.message : 'Request failed.';
}

function dayLabel(days: number): string {
  return days === 1 ? '1 day' : `${days} days`;
}

function formatDate(iso: string): string {
  return new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

function linkStatus(link: ShareLink): string {
  if (link.revoked_at !== null) return `Revoked ${formatDate(link.revoked_at)}`;
  if (!link.active) return `Expired ${formatDate(link.expires_at)}`;
  return `Expires ${formatDate(link.expires_at)}`;
}

/**
 * Public, read-only links to one item: create one (1, 7 or 30 days), copy it,
 * and see or revoke existing ones. The server decides who may do each.
 */
export function ShareLinksDialog({ mediaUlid, open, onOpenChange }: ShareLinksDialogProps) {
  const [links, setLinks] = useState<ShareLink[]>([]);
  const [meta, setMeta] = useState<ShareLinksMeta | null>(null);
  const [includePreview, setIncludePreview] = useState(false);
  const [includeLive, setIncludeLive] = useState(false);
  const [days, setDays] = useState(7);
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const base = `/api/media/by-ulid/${encodeURIComponent(mediaUlid)}/share-links`;

  const load = useCallback(async (): Promise<void> => {
    setIncludeLive(false);
    setIncludePreview(false);
    setLoading(true);
    setError('');
    try {
      const response = await fetchWrapper.get(base) as { data: ShareLink[]; meta: ShareLinksMeta };
      setLinks(response.data);
      setMeta(response.meta);
      setDays(response.meta.default_expiry_days);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setLoading(false);
    }
  }, [base]);

  useEffect(() => {
    if (open) void load();
  }, [open, load]);

  const copy = async (url: string): Promise<void> => {
    try {
      await navigator.clipboard.writeText(url);
      toast.success('Link copied. Anyone with it can view this item until it expires.');
    } catch {
      setError('Could not copy the link. Select and copy it from the field.');
    }
  };

  const create = async (): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      const response = await fetchWrapper.post(base, {
        expires_in_days: days,
        ...(meta?.can_include_live && includeLive ? { include_live: true } : {}),
        ...(meta?.can_include_preview && includePreview ? { include_preview: true } : {}),
      }) as { data: ShareLink };
      setIncludeLive(false);
      setIncludePreview(false);
      setLinks((current) => [response.data, ...current]);
      if (response.data.url) await copy(response.data.url);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  const revoke = async (link: ShareLink): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      const response = await fetchWrapper.delete(`/api/share-links/${encodeURIComponent(link.ulid)}`) as { data: ShareLink };
      setLinks((current) => current.map((row) => (row.ulid === link.ulid ? response.data : row)));
      toast.success('Link revoked.');
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open={open} onOpenChange={(next) => { if (!busy) onOpenChange(next); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Public link</DialogTitle>
          <DialogDescription>
            Anyone with the link can view this one item without signing in, until it expires or is revoked. They cannot comment, download the original video, or see anything else.
          </DialogDescription>
        </DialogHeader>
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        {loading && <p className="text-sm text-muted-foreground">Loading…</p>}
        {meta?.can_create && (
          <div className="space-y-2" data-test="share-link-create">
            <p id="share-link-expiry" className="text-sm font-medium">Expires after</p>
            <div className="flex flex-wrap gap-2" role="group" aria-labelledby="share-link-expiry">
              {meta.expiry_days.map((option) => (
                <Button
                  key={option}
                  type="button"
                  size="sm"
                  variant={option === days ? 'default' : 'outline'}
                  aria-pressed={option === days}
                  disabled={busy}
                  onClick={() => setDays(option)}
                >
                  {dayLabel(option)}
                </Button>
              ))}
            </div>
            {meta.can_include_preview && (
              <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" className="mt-1" checked={includePreview} disabled={busy || loading} onChange={(event) => setIncludePreview(event.target.checked)} />
                <span>
                  Show a link preview
                  <span className="block text-muted-foreground">
                    Messaging apps may keep the title and thumbnail after the link expires or you revoke it.
                  </span>
                </span>
              </label>
            )}
            {meta.can_include_live && (
              <label className="flex items-start gap-2 text-sm">
                <input type="checkbox" className="mt-1" checked={includeLive} disabled={busy || loading} onChange={(event) => setIncludeLive(event.target.checked)} />
                Include Live Photo playback. Anyone with this link can play the clip, including its audio.
              </label>
            )}
            <Button type="button" disabled={busy || loading} onClick={() => void create()}>
              {busy ? 'Working…' : 'Create and copy link'}
            </Button>
          </div>
        )}
        {meta && !meta.can_create && (
          <p className="text-sm text-muted-foreground">You cannot create a public link to this item now.</p>
        )}
        {links.length > 0 && (
          <ul className="max-h-72 space-y-3 overflow-y-auto" aria-label="Links">
            {links.map((link) => (
              <li key={link.ulid} className="space-y-1 rounded-md border p-2 text-sm" data-test="share-link-row">
                {link.url && <Input value={link.url} readOnly aria-label="Public link" onFocus={(event) => event.currentTarget.select()} />}
                <p className="text-muted-foreground">
                  {link.include_preview && 'Link preview · '}{link.include_live && 'Live Photo · '}{linkStatus(link)} · {link.view_count === 1 ? '1 view' : `${link.view_count} views`}
                  {!link.created_by.is_self && ` · Created by ${link.created_by.display_name}`}
                </p>
                {link.active && (
                  <div className="flex gap-2">
                    {link.url && <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => void copy(link.url ?? '')}>Copy</Button>}
                    <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => void revoke(link)}>Revoke</Button>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
      </DialogContent>
    </Dialog>
  );
}
