import { fireEvent, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { prepareReview } from './agent-photos';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { post: jest.fn() } }));

function review(steps: number) {
  const form = document.createElement('form');
  form.setAttribute('action', '/review');
  form.dataset.steps = String(steps);
  const check = document.createElement('input');
  check.type = 'checkbox';
  const confirmation = document.createElement('input');
  confirmation.name = 'confirmation';
  confirmation.value = 'test';
  const button = document.createElement('button');
  const status = document.createElement('p');
  status.setAttribute('role', 'status');
  form.append(check, confirmation, status, button);
  document.body.replaceChildren(form);
  return { form, check, button, status };
}

beforeEach(() => { jest.resetAllMocks(); });

test('requires every variant to load and the reviewer to check the box', async () => {
  const { form, check, button, status } = review(1);
  const images = [new Image(), new Image(), new Image()];
  for (const image of images) Object.defineProperty(image, 'naturalWidth', { value: 120, configurable: true });
  Object.defineProperty(images[2]!, 'complete', { value: false, configurable: true });
  prepareReview(form, images);
  expect(check.disabled).toBe(true);
  Object.defineProperties(images[2]!, { complete: { value: true }, naturalWidth: { value: 0, configurable: true } });
  fireEvent.error(images[2]!);
  expect(status.textContent).toMatch(/failed/);
  expect(button.disabled).toBe(true);
  fireEvent.submit(form);
  expect(fetchWrapper.post).not.toHaveBeenCalled();
  Object.defineProperty(images[2]!, 'naturalWidth', { value: 120 });
  fireEvent.load(images[2]!);
  expect(button.disabled).toBe(true);
  jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ changed: 1 });
  fireEvent.click(check);
  fireEvent.submit(form);
  fireEvent.submit(form);
  await waitFor(() => expect(status.textContent).toBe('Updated 1 photo.'));
  expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
});

test('stops on an uncertain response without replaying or advancing', async () => {
  const { form, check, status } = review(3);
  prepareReview(form, []);
  jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ changed: 1 }).mockRejectedValueOnce(new Error('offline'));
  fireEvent.click(check);
  fireEvent.submit(form);
  await waitFor(() => expect(status.textContent).toContain('Confirmed 1'));
  expect(jest.mocked(fetchWrapper.post).mock.calls).toEqual([0, 1].map((step) => ['/review', { confirmation: 'test', step }]));
});
