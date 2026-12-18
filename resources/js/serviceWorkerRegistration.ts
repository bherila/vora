/**
 * The app's one service worker (public/sw.js: push, notification clicks, the
 * Android share target and background uploads), registered the same way
 * everywhere so registrations never disagree. Its URL and scope stay /sw.js
 * and /. Scripts it imports (the background upload handler) are checked for
 * updates directly, never answered from the HTTP cache.
 */
export function registerAppWorker(): Promise<ServiceWorkerRegistration> {
  return navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' });
}
