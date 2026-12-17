import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex, utf8ToBytes } from '@noble/hashes/utils.js';

const KEY = 'vora:uploads:reservations';

interface Pending {
  fingerprint: string;
  request: string;
  expires: number;
}

function read(): Pending[] {
  const parsed: unknown = JSON.parse(localStorage.getItem(KEY) ?? '[]');
  return Array.isArray(parsed) ? parsed.filter((entry: Pending) =>
    entry?.expires > Date.now() && typeof entry.request === 'string' && typeof entry.fingerprint === 'string') : [];
}

/** Recover an interrupted single PUT by replaying the server's reservation
 * request. Never save the payload, the file or its signed URL. The owner,
 * exact payload and pending state are checked again by the server. */
export function pendingRequest(payload: object): { id: string; clear: () => void } {
  let id: string = crypto.randomUUID();
  try {
    const fingerprint = bytesToHex(sha256(utf8ToBytes(JSON.stringify(payload))));
    const recent = read();
    const prior = recent.find((entry) => entry.fingerprint === fingerprint);
    if (prior) id = prior.request;
    else {
      // Two simultaneous transfers per tab. Keep a few tabs' worth.
      recent.push({ fingerprint, request: id, expires: Date.now() + 86_400_000 });
      localStorage.setItem(KEY, JSON.stringify(recent.slice(-8)));
    }
  } catch { /* Storage is optional. */ }
  return { id, clear: () => {
    try {
      const remaining = read().filter((entry) => entry.request !== id);
      if (remaining.length) localStorage.setItem(KEY, JSON.stringify(remaining));
      else localStorage.removeItem(KEY);
    } catch { /* Ignore inaccessible storage. */ }
  } };
}
