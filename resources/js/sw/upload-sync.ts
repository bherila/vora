/**
 * Entry for public/build/sw-upload-sync.js (`vite build --mode sw`), loaded
 * by public/sw.js. See uploadSyncWorker.ts.
 */
import { UPLOAD_SYNC_PROBE } from '@/media/backgroundUpload';
import { startUploadSync, type UploadSyncGlobal } from '@/sw/uploadSyncWorker';

startUploadSync(self as unknown as UploadSyncGlobal);

// Only a worker that actually loaded this bundle can acknowledge the page.
self.addEventListener('message', (event: MessageEvent) => {
  if (event.data === UPLOAD_SYNC_PROBE && 'locks' in navigator) event.ports[0]?.postMessage(UPLOAD_SYNC_PROBE);
});
