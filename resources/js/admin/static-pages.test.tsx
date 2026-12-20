import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { AdminStaticPagesPage } from '@/admin/static-pages';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), put: jest.fn(), post: jest.fn() } }));

const get = jest.mocked(fetchWrapper.get);
const post = jest.mocked(fetchWrapper.post);

const defaults = [
  { slug: 'home', title: 'Example' },
  { slug: 'privacy', title: 'Privacy Policy' },
  { slug: 'terms', title: 'Terms of Service' },
];

function page(slug: string, title: string) {
  return { id: slug.length, slug, title, body_markdown: 'Edited.', variables: '{}', is_published: true, show_in_footer: false, footer_label: null, sort_order: 0 };
}

beforeEach(() => {
  jest.clearAllMocks();
  get.mockResolvedValue({ success: true, data: [page('home', 'Example')], defaults });
});

async function openConfirmation(): Promise<HTMLElement> {
  render(<AdminStaticPagesPage />);
  const button = await screen.findByRole('button', { name: 'Add missing default pages' });
  await waitFor(() => expect(button).toBeEnabled());
  fireEvent.click(button);

  return screen.findByRole('alertdialog');
}

it('asks before adding default pages, naming the missing ones, and does nothing on Cancel', async () => {
  const dialog = await openConfirmation();

  expect(dialog).toHaveTextContent('Add missing default pages?');
  expect(dialog).toHaveTextContent("This adds the default pages that don't exist yet: Privacy Policy, Terms of Service.");
  expect(dialog).toHaveTextContent('Pages that already exist are left unchanged, including any you have edited.');

  fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
  await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
  expect(post).not.toHaveBeenCalled();
});

it('adds the missing pages once confirmed and names what was added', async () => {
  post.mockResolvedValue({ success: true, data: {
    created: [{ slug: 'privacy', title: 'Privacy Policy' }, { slug: 'terms', title: 'Terms of Service' }],
    unchanged: [{ slug: 'home', title: 'Example' }],
  } });
  const dialog = await openConfirmation();

  fireEvent.click(within(dialog).getByRole('button', { name: 'Add missing pages' }));

  await waitFor(() => expect(post).toHaveBeenCalledWith('/api/admin/pages/seed-defaults', {}));
  expect(await screen.findByText('Added 2 pages: Privacy Policy, Terms of Service. Existing page left unchanged: Example.')).toBeInTheDocument();
  await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
});

it('says when every default page already exists', async () => {
  get.mockResolvedValue({ success: true, data: defaults.map(({ slug, title }) => page(slug, title)), defaults });
  post.mockResolvedValue({ success: true, data: { created: [], unchanged: defaults } });
  const dialog = await openConfirmation();

  expect(dialog).toHaveTextContent('All default pages already exist, so nothing will be added.');
  fireEvent.click(within(dialog).getByRole('button', { name: 'Add missing pages' }));

  expect(await screen.findByText('All default pages already exist. Nothing was changed.')).toBeInTheDocument();
});
