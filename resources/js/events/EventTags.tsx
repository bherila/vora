import { useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { eventError } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';
import { type MediaTag, useTagCatalog } from '@/media/tags';

interface TagFiltersProps {
  tags: MediaTag[];
  source: string;
  tag: string;
  onChange: (filter: 'source' | 'tag', value: string) => void;
}

const selectClass = 'h-9 max-w-full min-w-0 rounded-md border bg-background px-2 text-sm';

export function TagFilters({ tags, source, tag, onChange }: TagFiltersProps) {
  if (!tags.length && !source && !tag) return null;
  const custom = tags.filter((entry) => entry.slug !== 'official');
  const shortcuts = custom.filter((entry) => entry.promoted).slice(0, 4);
  const showSource = !!source || tags.some((entry) => entry.slug === 'official');
  const more = custom.length > shortcuts.length || (tag && !shortcuts.some((entry) => entry.slug === tag));
  return <div className="flex flex-wrap items-center gap-2">
    {showSource && <div role="group" aria-label={t('Media source')} className="inline-flex rounded-md border p-0.5">
      {['', 'official', 'community'].map((value, i) =>
        <Button key={value} size="sm" className="max-sm:px-2" variant={source === value ? 'default' : 'ghost'} aria-pressed={source === value} onClick={() => onChange('source', value)}>{[t('All'), t('Official'), t('Community')][i]}</Button>,
      )}
    </div>}
    {shortcuts.map((entry) => <Button key={entry.id} size="sm" className={showSource ? 'hidden max-w-full rounded-full sm:inline-flex' : 'max-w-full rounded-full'} variant={tag === entry.slug ? 'default' : 'outline'} aria-pressed={tag === entry.slug} onClick={() => onChange('tag', tag === entry.slug ? '' : entry.slug)}><span className="truncate">{entry.name}</span></Button>)}
    {(more || (showSource && custom.length > 0)) && <select className={selectClass + (more ? '' : ' sm:hidden') + (showSource ? ' max-sm:w-24 max-sm:grow' : '')} aria-label={t('Filter by tag')} value={tag} onChange={(event) => onChange('tag', event.target.value)}>
      <option value="">{t('All tags')}</option>
      {tag && !custom.some((entry) => entry.slug === tag) && <option value={tag}>{t('Unavailable tag')}</option>}
      {custom.map((entry) => <option key={entry.id} value={entry.slug}>{entry.name}</option>)}
    </select>}
  </div>;
}

interface TagPreview {
  confirmation: string;
  label: string;
  matched: number;
  changed: number;
  uploaders: number;
  events: number;
}

interface EventTagEditorProps {
  filters: string;
  selected: string[];
  context: string;
  proposal: URLSearchParams | null;
  onClose: (changed: boolean) => void;
}

export function EventTagEditor({ filters, selected, context, proposal, onClose }: EventTagEditorProps) {
  const { tags, error, setError } = useTagCatalog();
  const [action, setAction] = useState(proposal?.get('action') ?? 'add');
  const [label, setLabel] = useState(proposal?.get('label') ?? 'official');
  const [scope, setScope] = useState(!proposal && selected.length ? 'selected' : 'matching');
  const [preview, setPreview] = useState<TagPreview | null>(null);
  const [busy, setBusy] = useState(false);
  const tag = tags.find((entry) => entry.slug === label);
  const adding = action === 'add';

  async function submit() {
    setError('');
    setBusy(true);
    try {
      const body = {
        scope, action, label,
        ...(scope === 'selected' ? { files: selected } : Object.fromEntries(new URLSearchParams(filters))),
        ...(proposal && { proposal: proposal.get('proposal') }),
        ...(preview && { confirmation: preview.confirmation }),
      };
      const { data } = await fetchWrapper.post('/api/admin/events/media/tags', body) as { data: TagPreview };
      if (!preview) setPreview(data);
      else {
        toast.success(adding
          ? tc(':tag added to :count upload.|:tag added to :count uploads.', data.changed, { tag: data.label })
          : tc(':tag removed from :count upload.|:tag removed from :count uploads.', data.changed, { tag: data.label }));
        onClose(true);
      }
    } catch (err) {
      setPreview(null);
      setError(eventError(err));
    } finally {
      setBusy(false);
    }
  }

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(false); }}>
    <DialogContent className="max-h-[90vh] overflow-auto">
      <DialogHeader>
        <DialogTitle>{proposal ? t('Review suggested tags') : t('Tag media')}</DialogTitle>
        <DialogDescription>{context}. {t('Tags leave sharing settings unchanged.')}</DialogDescription>
      </DialogHeader>
      <fieldset className="grid min-w-0 gap-3 text-sm" disabled={busy || !!preview || !!proposal}>
        <label className="grid gap-1">{t('Apply to')}
          <select className={selectClass} value={scope} onChange={(event) => setScope(event.target.value)}>
            {selected.length > 0 && <option value="selected">{tc('Selected uploads (:count)', selected.length)}</option>}
            <option value="matching">{t('All matching uploads')}</option>
          </select>
        </label>
        {scope === 'matching' && <p>{t('Includes every ready upload matching the current filters, across all pages and versions.')}</p>}
        <div className="flex gap-2">
          <label className="grid gap-1">{t('Action')}<select className={selectClass} value={action} onChange={(event) => setAction(event.target.value)}>
            <option value="add">{t('Add')}</option><option value="remove">{t('Remove')}</option>
          </select></label>
          <label className="grid min-w-0 grow gap-1">{t('Tag')}<select className={selectClass} value={label} onChange={(event) => setLabel(event.target.value)}>
            {!tag && <option value={label}>{tags.length ? t('Unavailable tag') : t('Loading…')}</option>}
            {tags.map((entry) => <option key={entry.id} value={entry.slug}>{entry.name}</option>)}
          </select></label>
        </div>
      </fieldset>
      {preview && <div role="status" className="grid gap-1 rounded-md bg-muted p-3 text-sm">
        <strong>{t(':changed of :matched uploads will change', { changed: preview.changed, matched: preview.matched })}</strong>
        <span>{tc(':count Event|:count Events', preview.events)} · {tc(':count uploader|:count uploaders', preview.uploaders)}</span>
      </div>}
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <DialogFooter>
        {preview && !proposal && <Button variant="ghost" disabled={busy} onClick={() => setPreview(null)}>{t('Edit')}</Button>}
        <Button variant="outline" disabled={busy} onClick={() => onClose(false)}>{t('Cancel')}</Button>
        <Button disabled={busy || !tag || preview?.changed === 0} onClick={() => void submit()}>
          {preview ? adding ? t('Add :tag', { tag: preview.label }) : t('Remove :tag', { tag: preview.label }) : t('Preview changes')}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>;
}
