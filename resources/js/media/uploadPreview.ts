import { generatePhotoThumbnail, supportsClientDerivatives } from '@/media/imageProcessing';

// A queued file can be scrolled past before its turn. Drop that work and
// leave capacity for the two uploads preparing their own derivatives.
const queue = new Set<() => Promise<void>>();
let running = 0;

function drain(): void {
  const next = queue.values().next().value;
  if (running || !next) return;
  queue.delete(next);
  running++;
  void next().finally(() => { running--; drain(); });
}

/** Decode at most one extra image, and only for tiles near the viewport. */
export function requestPreview(file: File, element: Element, show: (image: Blob) => void): () => void {
  let active = true;
  let started = false;
  const work = async (): Promise<void> => {
    started = true;
    try {
      const thumbnail = supportsClientDerivatives() ? await generatePhotoThumbnail(file) : file;
      if (active) show(thumbnail);
    } catch { /* An unsupported preview must never affect the upload. */ }
  };
  const enqueue = (): void => {
    if (started || !active) return;
    queue.add(work);
    drain();
  };
  const observer = typeof IntersectionObserver === 'undefined' ? null : new IntersectionObserver(([entry]) => {
    if (entry?.isIntersecting) enqueue();
    else queue.delete(work);
  }, { rootMargin: '350px 0px' });
  if (observer) observer.observe(element);
  else enqueue();
  return () => {
    active = false;
    queue.delete(work);
    observer?.disconnect();
  };
}
