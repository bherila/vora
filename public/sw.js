// No caches live here, so a new version can take over open pages at once.
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
  let payload = {};

  if (event.data) {
    try {
      payload = event.data.json();
    } catch {
      payload = { title: 'Vora', body: event.data.text() };
    }
  }

  const title = payload.title || 'Vora';
  const options = {
    body: payload.body || '',
    icon: payload.icon || '/favicon.ico',
    badge: payload.badge || '/favicon.ico',
    data: payload.data || {},
  };
  // A later notification with the same tag (an upload reminder) replaces the earlier one.
  if (typeof payload.tag === 'string' && payload.tag) options.tag = payload.tag;

  event.waitUntil(self.registration.showNotification(title, options));
});

// Only this site's pages open from a notification.
function sameOriginUrl(target) {
  try {
    const url = new URL(typeof target === 'string' && target ? target : '/', self.location.origin);
    return url.origin === self.location.origin ? url : new URL('/', self.location.origin);
  } catch {
    return new URL('/', self.location.origin);
  }
}

self.addEventListener('notificationclick', (event) => {
  event.notification.close();

  const data = event.notification.data || {};
  // An upload reminder only brings back the upload page. That page checks the
  // signed-in account and its batch with the server before showing anything,
  // and never submits, discards or starts an upload by itself.
  const uploadReminder = data.type === 'upload_reminder';
  const target = uploadReminder ? new URL('/upload', self.location.origin) : sameOriginUrl(data.url);

  event.waitUntil((async () => {
    const clientList = await clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of clientList) {
      const url = new URL(client.url);
      const match = uploadReminder
        ? url.origin === target.origin && url.pathname === target.pathname
        : url.href === target.href;
      if (match && 'focus' in client) {
        return client.focus();
      }
    }

    return clients.openWindow(target.href);
  })());
});

// Android share sheet: the web app manifest's share_target posts shared photos
// and videos here. Keep them in IndexedDB for the upload page to pick up, then
// open it on the Event destination. Names match resources/js/events/sharedFiles.ts.
const SHARE_PATH = '/events/share';

function openShareDatabase() {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open('vora-share-target', 1);
    request.onupgradeneeded = () => request.result.createObjectStore('shares');
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
  });
}

async function keepSharedFiles(files) {
  const db = await openShareDatabase();
  try {
    await new Promise((resolve, reject) => {
      const transaction = db.transaction('shares', 'readwrite');
      transaction.objectStore('shares').put(files, 'pending');
      transaction.oncomplete = resolve;
      transaction.onerror = () => reject(transaction.error);
    });
  } finally {
    db.close();
  }
}

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'POST' || url.origin !== self.location.origin || url.pathname !== SHARE_PATH) return;

  event.respondWith((async () => {
    try {
      const form = await event.request.formData();
      const files = form.getAll('media').filter((value) => value instanceof File && value.size > 0);
      await keepSharedFiles(files);
      return Response.redirect('/upload?to=event&shared=1', 303);
    } catch {
      return Response.redirect('/events', 303);
    }
  })());
});

// ---- Background upload sync (#508) ----------------------------------------
// Kept apart from push, notification clicks and the share target above: none
// of them depend on it. A separately built classic script (`vite build --mode
// sw`, see vite.config.ts) adds only the `sync` handler for small batches of
// private photo uploads and a channel to open upload pages. Where it is not
// built (the dev server) or cannot load, background uploads are off and the
// upload page works as before.
try {
  importScripts('/build/sw-upload-sync.js');
} catch {
  // Foreground uploads only.
}
