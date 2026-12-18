import { debugQueueLimits, formatDebugReading, nextMarks, parseUploadDebug, readUploadDebug, UPLOAD_DEBUG_KEY, type UploadDebugMode } from '@/media/uploadDebug';
import { UPLOAD_QUEUE_LIMITS } from '@/media/uploadQueueStore';

function memoryStorage(initial: Record<string, string> = {}): Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> & { data: Map<string, string> } {
  const data = new Map(Object.entries(initial));
  return {
    data,
    getItem: (key) => data.get(key) ?? null,
    setItem: (key, value) => { data.set(key, value); },
    removeItem: (key) => { data.delete(key); },
  };
}

describe('parseUploadDebug', () => {
  it('accepts only the documented values', () => {
    expect(parseUploadDebug('1')).toEqual({ persistence: 'on', budgetMiB: null });
    expect(parseUploadDebug(' ON ')).toEqual({ persistence: 'on', budgetMiB: null });
    expect(parseUploadDebug('off')).toEqual({ persistence: 'off' });
    expect(parseUploadDebug('25')).toEqual({ persistence: 'on', budgetMiB: 25 });
    expect(parseUploadDebug('50')).toEqual({ persistence: 'on', budgetMiB: 50 });
    expect(parseUploadDebug('100')).toEqual({ persistence: 'on', budgetMiB: 100 });
    for (const value of [null, undefined, '', '0', 'true', '200', '1000', '24', '-25', '25.5', '1e2', 'clear']) {
      expect(parseUploadDebug(value)).toBeNull();
    }
  });
});

describe('readUploadDebug', () => {
  it('is off for the normal app: no query, nothing stored, nothing written', () => {
    const storage = memoryStorage();
    expect(readUploadDebug({ search: '', storage })).toBeNull();
    expect(readUploadDebug({ search: '?other=1', storage })).toBeNull();
    expect(readUploadDebug(null)).toBeNull();
    expect(storage.data.size).toBe(0);
  });

  it('keeps a query flag so a reopened page measures the same budget', () => {
    const storage = memoryStorage();
    expect(readUploadDebug({ search: '?upload-debug=50', storage })).toEqual({ persistence: 'on', budgetMiB: 50 });
    expect(storage.data.get(UPLOAD_DEBUG_KEY)).toBe('50');
    expect(readUploadDebug({ search: '', storage })).toEqual({ persistence: 'on', budgetMiB: 50 });
    expect(readUploadDebug({ search: '?upload-debug=off', storage })).toEqual({ persistence: 'off' });
    expect(readUploadDebug({ search: '', storage })).toEqual({ persistence: 'off' });
  });

  it('clears the stored flag', () => {
    const storage = memoryStorage({ [UPLOAD_DEBUG_KEY]: '25' });
    expect(readUploadDebug({ search: '?upload-debug=clear', storage })).toBeNull();
    expect(storage.data.size).toBe(0);
    expect(readUploadDebug({ search: '', storage })).toBeNull();
  });

  it('ignores an unknown query and a damaged stored value', () => {
    const storage = memoryStorage({ [UPLOAD_DEBUG_KEY]: '100' });
    expect(readUploadDebug({ search: '?upload-debug=999', storage })).toEqual({ persistence: 'on', budgetMiB: 100 });
    expect(storage.data.get(UPLOAD_DEBUG_KEY)).toBe('100');
    expect(readUploadDebug({ search: '', storage: memoryStorage({ [UPLOAD_DEBUG_KEY]: '4096' }) })).toBeNull();
  });

  it('still honors the query for this load when storage throws', () => {
    const throwing = { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); }, removeItem: () => { throw new Error('blocked'); } };
    expect(readUploadDebug({ search: '?upload-debug=25', storage: throwing })).toEqual({ persistence: 'on', budgetMiB: 25 });
    expect(readUploadDebug({ search: '', storage: throwing })).toBeNull();
    expect(readUploadDebug({ search: '?upload-debug=clear', storage: throwing })).toBeNull();
  });
});

describe('debugQueueLimits', () => {
  it('changes nothing unless a budget is chosen', () => {
    expect(debugQueueLimits(null)).toBeUndefined();
    expect(debugQueueLimits({ persistence: 'off' })).toBeUndefined();
    expect(debugQueueLimits({ persistence: 'on', budgetMiB: null })).toBeUndefined();
  });

  it('sets both byte budgets to the chosen MiB, never above the default', () => {
    expect(debugQueueLimits({ persistence: 'on', budgetMiB: 25 })).toEqual({ originBytes: 26_214_400, batchAttemptBytes: 26_214_400 });
    expect(debugQueueLimits({ persistence: 'on', budgetMiB: 50 })).toEqual({ originBytes: 52_428_800, batchAttemptBytes: 52_428_800 });
    const largest = debugQueueLimits({ persistence: 'on', budgetMiB: 100 })!;
    expect(largest.originBytes).toBe(UPLOAD_QUEUE_LIMITS.originBytes);
    expect(largest.batchAttemptBytes).toBe(UPLOAD_QUEUE_LIMITS.batchAttemptBytes);
  });
});

describe('nextMarks', () => {
  const none = { selected: null, firstUpload: null, firstStored: null, allUploaded: null };

  it('records each mark once, the first time it is seen', () => {
    let marks = nextMarks(none, { total: 0, uploading: 0, uploaded: 0, failed: 0 }, 0, 10);
    expect(marks).toEqual(none);
    marks = nextMarks(marks, { total: 3, uploading: 0, uploaded: 0, failed: 0 }, 0, 100);
    marks = nextMarks(marks, { total: 3, uploading: 2, uploaded: 0, failed: 0 }, 1, 250);
    marks = nextMarks(marks, { total: 3, uploading: 1, uploaded: 2, failed: 0 }, 0, 900);
    marks = nextMarks(marks, { total: 3, uploading: 0, uploaded: 3, failed: 0 }, 0, 1_400);
    marks = nextMarks(marks, { total: 4, uploading: 1, uploaded: 3, failed: 0 }, 2, 2_000);
    expect(marks).toEqual({ selected: 100, firstUpload: 250, firstStored: 250, allUploaded: 1_400 });
  });
});

describe('formatDebugReading', () => {
  it('shows counters, bytes and times only', () => {
    const mode: UploadDebugMode = { persistence: 'on', budgetMiB: 25 };
    const lines = formatDebugReading({
      mode,
      tiles: { total: 600, uploading: 2, uploaded: 60, failed: 1 },
      kept: { files: 15, bytes: 25_000_005 },
      stats: { attemptedBytes: 26_000_000, storedBytes: 25_000_005, peakStagedBytes: 26_000_000, quotaErrors: 0, refused: { batch: 1, origin: 3 } },
      estimate: { usage: 30_000_000, quota: 10_000_000_000, peakUsage: 31_000_000 },
      frames: { stalls: 2, longestMs: 83.4 },
      marks: { selected: 1_000, firstUpload: 1_250, firstStored: 1_900, allUploaded: null },
    });
    expect(lines).toEqual([
      'Mode: local copies on, 25 MiB budget',
      'Files: 600 selected, 2 uploading, 60 uploaded, 1 failed',
      'Kept now: 15 files, 25.0 MB',
      'Attempted writes: 26.0 MB; stored 25.0 MB; peak staged 26.0 MB',
      'Quota errors: 0; refusals: batch 1, origin 3',
      'Storage estimate: 30.0 MB used of 10000.0 MB; peak 31.0 MB',
      'Frame stalls over 50 ms: 2; longest 83 ms',
      'Times: selection to first upload 0.3 s; first kept 0.9 s; all uploaded n/a',
    ]);
  });

  it('says when nothing is known yet', () => {
    const lines = formatDebugReading({
      mode: { persistence: 'off' },
      tiles: { total: 0, uploading: 0, uploaded: 0, failed: 0 },
      kept: { files: 0, bytes: 0 },
      stats: null,
      estimate: { usage: null, quota: null, peakUsage: null },
      frames: { stalls: 0, longestMs: 0 },
      marks: { selected: null, firstUpload: null, firstStored: null, allUploaded: null },
    });
    expect(lines[0]).toBe('Mode: local copies off (baseline)');
    expect(lines[3]).toBe('Attempted writes: n/a; stored n/a; peak staged n/a');
    expect(lines[5]).toBe('Storage estimate: n/a used of n/a; peak n/a');
    expect(lines[7]).toBe('Times: selection to first upload n/a; first kept n/a; all uploaded n/a');
  });
});
