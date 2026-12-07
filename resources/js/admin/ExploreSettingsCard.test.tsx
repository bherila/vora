import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { ExploreSettingsCard } from './ExploreSettingsCard';

let mockInitial: Record<string, unknown> = {};
jest.mock('@/initialData', () => ({ readInitialData: () => mockInitial }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { put: jest.fn() } }));

beforeEach(() => {
  // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
  mockInitial = {};
  jest.mocked(fetchWrapper.put).mockReset();
});

it('starts off when the page sends no setting', () => {
  render(<ExploreSettingsCard />);

  expect(screen.getByRole('checkbox', { name: /Show who shared each item/ })).toHaveAttribute('aria-checked', 'false');
});

it('saves the switch and shows the value the server kept', async () => {
  mockInitial = { media_settings: { explore_show_uploader: false } };
  jest.mocked(fetchWrapper.put).mockResolvedValue({ success: true, data: { explore_show_uploader: true } });
  render(<ExploreSettingsCard />);

  fireEvent.click(screen.getByRole('checkbox', { name: /Show who shared each item/ }));

  await waitFor(() => expect(screen.getByRole('checkbox', { name: /Show who shared each item/ })).toHaveAttribute('aria-checked', 'true'));
  expect(fetchWrapper.put).toHaveBeenCalledWith('/api/admin/media/settings', { explore_show_uploader: true });
});

it('keeps the old value and says so when the save fails', async () => {
  mockInitial = { media_settings: { explore_show_uploader: true } };
  jest.mocked(fetchWrapper.put).mockRejectedValue('Not allowed.');
  render(<ExploreSettingsCard />);

  fireEvent.click(screen.getByRole('checkbox', { name: /Show who shared each item/ }));

  expect(await screen.findByRole('alert')).toHaveTextContent('Not allowed.');
  expect(screen.getByRole('checkbox', { name: /Show who shared each item/ })).toHaveAttribute('aria-checked', 'true');
});
