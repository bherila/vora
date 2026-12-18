/**
 * Entry for public/build/sw-upload-sync.js (`vite build --mode sw`), loaded
 * by public/sw.js. See uploadSyncWorker.ts.
 */
import { startUploadSync, type UploadSyncGlobal } from '@/sw/uploadSyncWorker';

startUploadSync(self as unknown as UploadSyncGlobal);
