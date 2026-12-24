import { fireEvent, render, screen } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import type { SiteFeaturesState } from './site-features';
import { SiteColorPicker } from './SiteColorPicker';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), putResponse: jest.fn() } }));

function state(value: string, revision: number): SiteFeaturesState {
  const option = (key: string, label: string) => ({ value: key, label, requires: null, notice: null });
  return {
    revision, saved: true, features: [], changes: [],
    preferences: [{
      key: 'accent', label: 'Site color', description: 'Colors the top bar.', feature: null, value,
      options: [option('ocean', 'Ocean'), option('forest', 'Forest')],
    }],
  };
}

describe('SiteColorPicker', () => {
  beforeEach(() => {
    delete document.documentElement.dataset.accent;
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: state('ocean', 4) });
  });

  it('previews a color on the page, then saves only that preference', async () => {
    jest.mocked(fetchWrapper.putResponse).mockResolvedValue({ ok: true, status: 200, data: { data: state('forest', 5) } });
    render(<SiteColorPicker />);
    expect(await screen.findByRole('radio', { name: 'Ocean' })).toBeChecked();
    const save = screen.getByRole('button', { name: 'Save color' });
    expect(save).toBeDisabled();

    fireEvent.click(screen.getByRole('radio', { name: 'Forest' }));
    expect(document.documentElement.dataset.accent).toBe('forest');
    fireEvent.click(save);

    expect(await screen.findByRole('status')).toHaveTextContent('Site color saved.');
    expect(fetchWrapper.putResponse).toHaveBeenCalledWith('/api/admin/features', { revision: 4, features: {}, preferences: { accent: 'forest' } });
    expect(save).toBeDisabled();
  });

  it('keeps the choice after another admin saved, and saves it on the new revision', async () => {
    jest.mocked(fetchWrapper.putResponse)
      .mockResolvedValueOnce({ ok: false, status: 409, data: { data: state('ocean', 9) } })
      .mockResolvedValueOnce({ ok: true, status: 200, data: { data: state('forest', 10) } });
    render(<SiteColorPicker />);
    fireEvent.click(await screen.findByRole('radio', { name: 'Forest' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save color' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('nothing was saved');
    expect(screen.getByRole('radio', { name: 'Forest' })).toBeChecked();

    fireEvent.click(screen.getByRole('button', { name: 'Save color' }));
    expect(await screen.findByRole('status')).toHaveTextContent('Site color saved.');
    expect(fetchWrapper.putResponse).toHaveBeenLastCalledWith('/api/admin/features', expect.objectContaining({ revision: 9 }));
  });

  it("shows the server's message when the color cannot be saved", async () => {
    jest.mocked(fetchWrapper.putResponse).mockResolvedValue({ ok: false, status: 422, data: { message: 'Messaging needs Following.' } });
    render(<SiteColorPicker />);
    fireEvent.click(await screen.findByRole('radio', { name: 'Forest' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save color' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Messaging needs Following.');
  });
});
