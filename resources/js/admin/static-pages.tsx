import { type FormEvent, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AdminPage } from '@/admin/AdminPage';
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';

interface StaticPage {
  id: number;
  slug: string;
  title: string;
  body_markdown: string;
  variables: string | Record<string, string> | null;
  is_published: boolean;
  show_in_footer: boolean;
  footer_label: string | null;
  sort_order: number;
}

interface PageSummary {
  slug: string;
  title: string;
}

interface SeedDefaultsResult {
  created: PageSummary[];
  unchanged: PageSummary[];
}

interface PageForm {
  slug: string;
  title: string;
  body_markdown: string;
  variables_json: string;
  is_published: boolean;
  show_in_footer: boolean;
  footer_label: string;
  sort_order: string;
}

function emptyForm(): PageForm {
  return {
    slug: '',
    title: '',
    body_markdown: '',
    variables_json: '{}',
    is_published: true,
    show_in_footer: false,
    footer_label: '',
    sort_order: '0',
  };
}

function formFromPage(page: StaticPage): PageForm {
  const variables = typeof page.variables === 'string'
    ? page.variables
    : JSON.stringify(page.variables ?? {}, null, 2);

  return {
    slug: page.slug,
    title: page.title,
    body_markdown: page.body_markdown,
    variables_json: variables,
    is_published: page.is_published,
    show_in_footer: page.show_in_footer,
    footer_label: page.footer_label ?? '',
    sort_order: String(page.sort_order),
  };
}

function payloadFromForm(form: PageForm) {
  return {
    slug: form.slug,
    title: form.title,
    body_markdown: form.body_markdown,
    variables: JSON.parse(form.variables_json || '{}') as Record<string, string>,
    is_published: form.is_published,
    show_in_footer: form.show_in_footer,
    footer_label: form.footer_label || null,
    sort_order: Number(form.sort_order || 0),
  };
}

function listTitles(pages: PageSummary[]): string {
  return pages.map((page) => page.title).join(', ');
}

/** What "Add missing default pages" did, for the result notice. */
function seedResultMessage(result: SeedDefaultsResult): string {
  if (result.created.length === 0) {
    return t('All default pages already exist. Nothing was changed.');
  }

  const added = tc('Added 1 page|Added :count pages', result.created.length);
  const kept = result.unchanged.length === 0
    ? ''
    : ` ${tc('Existing page left unchanged: :unchanged.|Existing pages left unchanged: :unchanged.', result.unchanged.length, { unchanged: listTitles(result.unchanged) })}`;

  return `${added}: ${listTitles(result.created)}.${kept}`;
}

function getErrorMessage(error: unknown): string {
  // fetchWrapper rejects failed responses with a plain string (Laravel's message),
  // so surface that instead of the generic fallback for validation/auth errors.
  if (typeof error === 'string') {
    return error;
  }

  return error instanceof Error ? error.message : t('Request failed.');
}

export function AdminStaticPagesPage() {
  const [pages, setPages] = useState<StaticPage[]>([]);
  const [defaults, setDefaults] = useState<PageSummary[]>([]);
  const [confirmingSeed, setConfirmingSeed] = useState(false);
  const [selected, setSelected] = useState<StaticPage | null>(null);
  const [form, setForm] = useState<PageForm>(emptyForm());
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');

  const loadPages = async (): Promise<void> => {
    setLoading(true);
    setError('');
    try {
      const response = await fetchWrapper.get('/api/admin/pages') as { success: boolean; data: StaticPage[]; defaults?: PageSummary[] };
      setPages(response.data ?? []);
      setDefaults(response.defaults ?? []);
    } catch (err) {
      setError(getErrorMessage(err));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void loadPages();
  }, []);

  const editPage = (page: StaticPage): void => {
    setSelected(page);
    setForm(formFromPage(page));
    setMessage('');
    setError('');
  };

  const newPage = (): void => {
    setSelected(null);
    setForm(emptyForm());
    setMessage('');
    setError('');
  };

  const savePage = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    setSaving(true);
    setError('');
    setMessage('');

    try {
      const payload = payloadFromForm(form);
      if (selected) {
        await fetchWrapper.put(`/api/admin/pages/${selected.id}`, payload);
      } else {
        await fetchWrapper.post('/api/admin/pages', payload);
      }
      setMessage(t('Page saved.'));
      await loadPages();
    } catch (err) {
      setError(getErrorMessage(err));
    } finally {
      setSaving(false);
    }
  };

  const seedDefaults = async (): Promise<void> => {
    setSaving(true);
    setError('');
    setMessage('');
    try {
      const response = await fetchWrapper.post('/api/admin/pages/seed-defaults', {}) as { success: boolean; data: SeedDefaultsResult };
      setMessage(seedResultMessage(response.data));
      setConfirmingSeed(false);
      await loadPages();
    } catch (err) {
      setError(getErrorMessage(err));
      setConfirmingSeed(false);
    } finally {
      setSaving(false);
    }
  };

  const existingSlugs = new Set(pages.map((page) => page.slug));
  const missingDefaults = defaults.filter((page) => !existingSlugs.has(page.slug));

  return (
    <AdminPage
      title={t('Static pages')}
      description={t('Edit markdown pages, boilerplate legal text, footer links, and template variables.')}
      actions={(
        <>
          <Button type="button" variant="outline" onClick={newPage}>{t('New page')}</Button>
          <AlertDialog open={confirmingSeed} onOpenChange={(next) => { if (!saving) setConfirmingSeed(next); }}>
            <Button type="button" variant="secondary" disabled={saving || loading} onClick={() => setConfirmingSeed(true)}>{t('Add missing default pages')}</Button>
            <AlertDialogContent>
              <AlertDialogHeader>
                <AlertDialogTitle>{t('Add missing default pages?')}</AlertDialogTitle>
                <AlertDialogDescription>
                  {missingDefaults.length === 0 ? t('All default pages already exist, so nothing will be added.') : tc('This adds the default page that don\'t exist yet: :missing_defaults.|This adds the default pages that don\'t exist yet: :missing_defaults.', missingDefaults.length, { missing_defaults: listTitles(missingDefaults) })}{' '}{t('Pages that already exist are left unchanged, including any you have edited.')}
                </AlertDialogDescription>
              </AlertDialogHeader>
              <AlertDialogFooter>
                <AlertDialogCancel disabled={saving}>{t('Cancel')}</AlertDialogCancel>
                <Button type="button" onClick={() => void seedDefaults()} disabled={saving}>
                  {saving ? t('Adding…') : t('Add missing pages')}
                </Button>
              </AlertDialogFooter>
            </AlertDialogContent>
          </AlertDialog>
        </>
      )}
    >

      {error && <div className="rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive">{error}</div>}
      {message && <div className="rounded-md border border-green-500/40 bg-green-500/10 p-3 text-sm text-green-700 dark:text-green-300">{message}</div>}

      <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
        <section className="rounded-lg border p-4">
          <h2 className="mb-3 text-lg font-semibold text-ui-title">{t('Pages')}</h2>
          {loading ? <p>{t('Loading…')}</p> : (
            <div className="space-y-2">
              {pages.map((page) => (
                <button key={page.id} type="button" className="block w-full rounded-md border p-3 text-left hover:bg-muted" onClick={() => editPage(page)}>
                  <span className="font-medium">{page.title}</span>
                  <span className="block text-xs text-muted-foreground">/{page.slug} {page.show_in_footer ? t('· footer') : ''} {page.is_published ? '' : t('· draft')}</span>
                </button>
              ))}
            </div>
          )}
        </section>

        <form className="space-y-4 rounded-lg border p-4" onSubmit={(event) => void savePage(event)}>
          <h2 className="text-lg font-semibold text-ui-title">{selected ? t('Edit :title', { title: selected.title }) : t('Create page')}</h2>
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="space-y-1 text-sm font-medium">{t('Slug')}<Input value={form.slug} onChange={(e) => setForm({ ...form, slug: e.target.value })} /></label>
            <label className="space-y-1 text-sm font-medium">{t('Title')}<Input value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} /></label>
            <label className="space-y-1 text-sm font-medium">{t('Footer label')}<Input value={form.footer_label} onChange={(e) => setForm({ ...form, footer_label: e.target.value })} /></label>
            <label className="space-y-1 text-sm font-medium">{t('Sort order')}<Input type="number" value={form.sort_order} onChange={(e) => setForm({ ...form, sort_order: e.target.value })} /></label>
          </div>
          <div className="flex flex-wrap gap-4 text-sm">
            <label className="flex items-center gap-2"><input type="checkbox" checked={form.is_published} onChange={(e) => setForm({ ...form, is_published: e.target.checked })} />{' '}{t('Published')}</label>
            <label className="flex items-center gap-2"><input type="checkbox" checked={form.show_in_footer} onChange={(e) => setForm({ ...form, show_in_footer: e.target.checked })} />{' '}{t('Show in footer')}</label>
          </div>
          <label className="space-y-1 text-sm font-medium">{t('Page variables (JSON)')}<Textarea rows={5} value={form.variables_json} onChange={(e) => setForm({ ...form, variables_json: e.target.value })} aria-describedby="page-variables-hint" /></label>
          <p id="page-variables-hint" className="-mt-2 text-xs text-muted-foreground">{t('Names and values the page text can use, for example {"last_updated": "2026-01-01"}. app_name and privacy_contact_email are filled in for you; a value here replaces them.')}</p>
          <label className="space-y-1 text-sm font-medium">{t('Markdown body')}<Textarea rows={18} value={form.body_markdown} onChange={(e) => setForm({ ...form, body_markdown: e.target.value })} /></label>
          <p className="text-xs text-muted-foreground">{t('Write a name in double braces, such as {{app_name}} or {{last_updated}}, in the body to insert its value.')}</p>
          <Button type="submit" disabled={saving}>{saving ? t('Saving…') : t('Save page')}</Button>
        </form>
      </div>
    </AdminPage>
  );
}

const root = document.getElementById('admin-static-pages');
if (root) {
  createRoot(root).render(<AdminStaticPagesPage />);
}
