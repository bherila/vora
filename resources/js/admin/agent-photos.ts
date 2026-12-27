import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';

export function prepareReview(form: HTMLFormElement, images: HTMLImageElement[]) {
  const button = form.querySelector('button')!;
  const check = form.querySelector<HTMLInputElement>('input[type=checkbox]')!;
  const status = form.querySelector<HTMLElement>('[role=status]')!;
  const steps = Number(form.dataset.steps);
  let started = false;

  const update = () => {
    if (started) return;
    const failed = images.some((image) => image.complete && !image.naturalWidth);
    const loading = images.some((image) => !image.complete);
    check.disabled = failed || loading;
    button.disabled = !check.checked || check.disabled;
    status.textContent = failed ? t('A preview failed. Refresh before confirming.') : loading ? t('Loading previews…') : '';
  };
  for (const image of images) {
    image.addEventListener('load', update);
    image.addEventListener('error', update);
  }
  check.addEventListener('change', update);
  update();
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    update();
    if (started || button.disabled) return;
    started = true;
    button.disabled = check.disabled = true;
    const confirmation = new FormData(form).get('confirmation');
    let changed = 0;
    try {
      for (let step = 0; step < steps; step++) {
        status.textContent = t('Applying step :step of :steps…', { step: step + 1, steps });
        const result: { changed: number } = await fetchWrapper.post(form.getAttribute('action')!, { confirmation, step });
        if (!result?.changed) throw new Error();
        changed += result.changed;
      }
      status.textContent = tc('Updated :count photo.|Updated :count photos.', changed);
    } catch {
      status.textContent = t('Confirmed :changed updates before stopping. Check the gallery and request a fresh preview for the remaining photos.', { changed });
    }
  });
}

const review = document.querySelector<HTMLFormElement>('#confirm-photos');
if (review) prepareReview(review, Array.from(document.querySelectorAll<HTMLImageElement>('#reviewed-photos img')));
