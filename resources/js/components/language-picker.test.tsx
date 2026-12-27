import { readFileSync } from 'node:fs';

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { toast } from 'sonner';

import { LanguagePicker,LANGUAGES } from '@/components/language-picker';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { post: jest.fn() } }));
jest.mock('sonner', () => ({ toast: { error: jest.fn() } }));

beforeEach(() => {
  jest.clearAllMocks();
  document.documentElement.lang = 'fr';
});
afterEach(() => { document.documentElement.lang = ''; });

it('saves the choice and shows the page again', async () => {
  jest.mocked(fetchWrapper.post).mockResolvedValue({});
  const reload = jest.fn();
  render(<LanguagePicker reload={reload} />);

  const picker = screen.getByRole('combobox', { name: 'Language' });
  expect(picker).toHaveValue('fr');
  fireEvent.change(picker, { target: { value: 'zh-Hant' } });

  await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/locale', { locale: 'zh_Hant' });
});

it('keeps the current language when saving fails', async () => {
  jest.mocked(fetchWrapper.post).mockRejectedValue('Too many tries.');
  const reload = jest.fn();
  render(<LanguagePicker reload={reload} />);
  fireEvent.change(screen.getByRole('combobox'), { target: { value: 'es' } });

  await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Too many tries.'));
  expect(screen.getByRole('combobox')).toBeEnabled();
  expect(screen.getByRole('combobox')).toHaveValue('fr');
  expect(reload).not.toHaveBeenCalled();
});

it('names each language in that language, as the server does', () => {
  render(<LanguagePicker compact />);
  for (const { code, name } of LANGUAGES) expect(screen.getByRole('option', { name })).toHaveAttribute('lang', code);

  const names = readFileSync('app/Support/Locales.php', 'utf8').match(/NAMES = \[(.*?)\];/s)?.[1] ?? '';
  const server = [...names.matchAll(/'(\w+)' => '([^']+)'/g)].map(([, code = '', name]) => ({ code: code.replace('_', '-'), name }));
  expect(server).toEqual([...LANGUAGES]);
});
