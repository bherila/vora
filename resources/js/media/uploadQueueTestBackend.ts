import type { QueueBackend, QueueTx, StoreName } from '@/media/uploadQueueStore';

interface Keyed {
  key: string;
}

/**
 * An in-memory stand-in for the IndexedDB backend, for tests only. Jest has
 * no IndexedDB and this repo does not depend on fake-indexeddb. Transactions
 * run one at a time, like overlapping readwrite transactions on the same
 * stores, and a body that throws leaves nothing behind. Several queues sharing
 * one backend model tabs and a worker on one origin.
 */
export class MemoryQueueBackend implements QueueBackend {
  readonly data = new Map<StoreName, Map<string, unknown>>([['entries', new Map()], ['blobs', new Map()], ['batches', new Map()], ['meta', new Map()]]);
  /** Fail the next blob writes with this error (for example a QuotaExceededError). */
  failBlobWrites: (() => Error) | null = null;
  /** Called before each transaction body; lets a test interleave work. */
  beforeRun: (() => Promise<void> | void) | null = null;
  transactions = 0;
  private tail: Promise<unknown> = Promise.resolve();

  run<T>(stores: readonly StoreName[], _mode: 'readonly' | 'readwrite', body: (tx: QueueTx) => Promise<T>): Promise<T> {
    const next = this.tail.then(async () => {
      await this.beforeRun?.();
      this.transactions++;
      const writes = new Map<StoreName, Map<string, unknown>>();
      const read = (store: StoreName, key: string): unknown => {
        if (!stores.includes(store)) throw new Error(`Store ${store} is not in this transaction.`);
        const pending = writes.get(store);
        return pending?.has(key) ? pending.get(key) : this.data.get(store)!.get(key);
      };
      const view = (store: StoreName, prefix: string): [string, unknown][] => {
        const merged = new Map(this.data.get(store)!);
        for (const [key, value] of writes.get(store) ?? []) {
          if (value === undefined) merged.delete(key);
          else merged.set(key, value);
        }
        return [...merged].filter(([key]) => key.startsWith(prefix)).sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
      };
      const write = (store: StoreName, key: string, value: unknown): void => {
        if (!stores.includes(store)) throw new Error(`Store ${store} is not in this transaction.`);
        if (!writes.has(store)) writes.set(store, new Map());
        writes.get(store)!.set(key, value);
      };
      const tx: QueueTx = {
        get: async (store, key) => {
          const value = read(store, key);
          return value === undefined ? undefined : typeof value === 'object' ? { ...value } : value;
        },
        put: async <V extends Keyed>(store: StoreName, value: V) => {
          if (store === 'blobs' && this.failBlobWrites) throw this.failBlobWrites();
          write(store, value.key, { ...value });
        },
        delete: async (store, key) => { write(store, key, undefined); },
        list: async (store, prefix) => view(store, prefix).map(([, value]) => (typeof value === 'object' ? { ...value } : value)),
        keys: async (store, prefix) => view(store, prefix).map(([key]) => key),
      };
      const result = await body(tx);
      for (const [store, changes] of writes) {
        for (const [key, value] of changes) {
          if (value === undefined) this.data.get(store)!.delete(key);
          else this.data.get(store)!.set(key, value);
        }
      }
      return result;
    });
    this.tail = next.catch(() => undefined);
    return next;
  }
}
