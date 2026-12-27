import { useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { eventError } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import { type MediaTag, tagCatalog, useTagCatalog } from '@/media/tags';

function Catalog() {
  const { tags, setTags, error, setError } = useTagCatalog();
  const [editing, setEditing] = useState<MediaTag | null>(null);
  const [name, setName] = useState('');
  const [promoted, setPromoted] = useState(false);
  const [busy, setBusy] = useState(false);
  const [deleting, setDeleting] = useState<number | null>(null);

  function edit(tag: MediaTag | null) {
    setEditing(tag);
    setName(tag?.name ?? '');
    setPromoted(tag?.promoted ?? false);
    setDeleting(null);
    setError('');
  }

  async function save(remove?: MediaTag) {
    setBusy(true);
    setError('');
    try {
      if (remove) {
        await fetchWrapper.delete(tagCatalog + '/' + remove.id);
        setTags(tags.filter((tag) => tag.id !== remove.id));
      } else {
        const body = { name, promoted };
        const result = (editing
          ? await fetchWrapper.put(tagCatalog + '/' + editing.id, body)
          : await fetchWrapper.post(tagCatalog, body)) as { data: MediaTag };
        setTags([...tags.filter((tag) => tag.id !== result.data.id), result.data].sort((a, b) => a.name.localeCompare(b.name)));
      }
      edit(null);
    } catch (err) {
      setError(eventError(err));
    } finally {
      setBusy(false);
    }
  }

  return <div className="mt-3 grid gap-3 text-sm">
    <p>{t('Tags are shared across the site. Apply them from the Events gallery. Community includes every upload without Official.')}</p>
    {tags.length > 0 && <fieldset disabled={busy} className="grid gap-2">
      <form className="flex flex-wrap items-center gap-2" onSubmit={(event) => { event.preventDefault(); void save(); }}>
        <Input className="w-48" required maxLength={40} aria-label={t('Tag name')} placeholder={t('e.g. Ceremony')} value={name} onChange={(event) => setName(event.target.value)} />
        <label className="flex items-center gap-2"><input type="checkbox" checked={promoted} onChange={(event) => setPromoted(event.target.checked)} />{t('Gallery shortcut')}</label>
        <Button size="sm" disabled={!name.trim()}>{editing ? t('Save changes') : t('Create tag')}</Button>
        {editing && <Button size="sm" type="button" variant="ghost" onClick={() => edit(null)}>{t('Cancel')}</Button>}
      </form>
      <ul className="max-h-64 divide-y overflow-auto">{tags.map((tag) =>
        <li className="flex flex-wrap items-center gap-2 py-2" key={tag.id}>
          <strong className="break-all">{tag.name}</strong>
          <span className="mr-auto break-all text-muted-foreground">{tag.slug}{tag.promoted && ` · ${t('Shortcut')}`}</span>
          {tag.slug === 'official' ? <span>{t('Built in')}</span> : deleting === tag.id ? <>
            <Button size="sm" variant="destructive" onClick={() => void save(tag)}>{t('Delete unused tag')}</Button>
            <Button size="sm" variant="ghost" onClick={() => setDeleting(null)}>{t('Cancel')}</Button>
          </> : <>
            <Button size="sm" variant="outline" aria-label={t('Edit :name', { name: tag.name })} onClick={() => edit(tag)}>{t('Edit')}</Button>
            <Button size="sm" variant="ghost" aria-label={t('Delete :name', { name: tag.name })} onClick={() => setDeleting(tag.id)}>{t('Delete')}</Button>
          </>}
        </li>,
      )}</ul>
    </fieldset>}
    {error && <p role="alert" className="text-destructive">{error}</p>}
  </div>;
}

export function MediaTagSettings() {
  const [open, setOpen] = useState(false);
  return <details className="rounded-xl border bg-card p-4" onToggle={(event) => setOpen(event.currentTarget.open)}>
    <summary className="cursor-pointer font-semibold">{t('Media tags')}</summary>
    {open && <Catalog />}
  </details>;
}
