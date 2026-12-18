import { type ReminderReport, reminderReport, ReminderSignal } from '@/media/uploadReminders';
import type { GridTile } from '@/media/useUploadGrid';

const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/phone';
const BATCH = '11111111-1111-4111-8111-111111111111';
const OTHER = '22222222-2222-4222-8222-222222222222';

function tile(id: number, status: GridTile['status'], changes: Partial<GridTile> = {}): GridTile {
  return {
    id, name: `IMG_${id}.HEIC`, file: new File(['x'], `IMG_${id}.HEIC`), liveClip: null, type: 'photo', status, progress: 0, error: null,
    hash: null, reservation: null, media: null, skip: null, thumbnailUrl: null, durationMs: null, live: false, processing: false, ...changes,
  };
}

function active(progress: number, remaining = 2): ReminderReport {
  return { state: 'active', remaining, progress };
}

describe('reminderReport', () => {
  it('counts files still to send and sums percentages, nothing more', () => {
    const report = reminderReport([
      tile(1, 'uploaded', { progress: 100 }),
      tile(2, 'uploading', { progress: 42.4 }),
      tile(3, 'waiting'),
      tile(4, 'failed', { failure: 'transient' }),
      tile(5, 'failed', { failure: 'permanent' }),
      tile(6, 'failed', { failure: 'stopped' }),
      tile(7, 'skipped'),
    ], null, false);
    expect(report).toEqual({ state: 'active', remaining: 3, progress: 142 });
    expect(JSON.stringify(report)).not.toContain('IMG_');
  });

  it('is finished when nothing is left or the batch was submitted, and paused while signed out', () => {
    expect(reminderReport([tile(1, 'uploaded', { progress: 100 }), tile(2, 'failed', { failure: 'permanent' })], null, false).state).toBe('finished');
    expect(reminderReport([tile(1, 'waiting')], null, true).state).toBe('finished');
    expect(reminderReport([tile(1, 'waiting')], 'sign-in', false).state).toBe('paused');
    expect(reminderReport([tile(1, 'waiting')], 'account', false).state).toBe('paused');
    expect(reminderReport([tile(1, 'failed', { failure: 'transient' })], 'destination', false).state).toBe('paused');
    expect(reminderReport([], null, false).state).toBe('finished');
  });
});

describe('ReminderSignal', () => {
  let now: number;
  let send: jest.Mock<Promise<boolean>, [string, ReminderReport & { endpoint: string; seq: number }]>;
  let signal: ReminderSignal;

  beforeEach(() => {
    jest.useFakeTimers();
    now = 1_700_000_000_000;
    send = jest.fn().mockResolvedValue(true);
    signal = new ReminderSignal(send, () => {}, () => now);
  });

  afterEach(() => {
    signal.dispose();
    jest.useRealTimers();
  });

  function advance(ms: number): void {
    now += ms;
    jest.advanceTimersByTime(ms);
  }

  it('sends nothing while reminders are off on this device', () => {
    signal.update(null, BATCH, active(0));
    signal.update(null, BATCH, active(50));
    signal.update(null, BATCH, { state: 'stopped', remaining: 2, progress: 50 });
    signal.leave();
    advance(5 * 60_000);
    expect(send).not.toHaveBeenCalled();
  });

  it('starts with the first active report and coalesces progress to one report a minute', () => {
    signal.update(ENDPOINT, BATCH, { state: 'finished', remaining: 0, progress: 0 });
    expect(send).not.toHaveBeenCalled();

    signal.update(ENDPOINT, BATCH, active(0));
    expect(send).toHaveBeenCalledTimes(1);
    for (let percent = 1; percent <= 50; percent++) {
      advance(1_000);
      signal.update(ENDPOINT, BATCH, active(percent));
    }
    // 50 progress events in 50 seconds: still one report.
    expect(send).toHaveBeenCalledTimes(1);
    advance(10_000);
    expect(send).toHaveBeenCalledTimes(2);
    expect(send.mock.calls[1]![1]).toMatchObject({ state: 'active', progress: 50, remaining: 2, endpoint: ENDPOINT });

    // No progress, no report.
    advance(5 * 60_000);
    expect(send).toHaveBeenCalledTimes(2);
    signal.update(ENDPOINT, BATCH, active(50));
    expect(send).toHaveBeenCalledTimes(2);
  });

  it('sends state changes at once, in increasing order', () => {
    signal.update(ENDPOINT, BATCH, active(0));
    advance(500);
    signal.update(ENDPOINT, BATCH, { state: 'paused', remaining: 2, progress: 0 });
    signal.update(ENDPOINT, BATCH, active(0));
    signal.update(ENDPOINT, BATCH, { state: 'finished', remaining: 0, progress: 200 });
    expect(send.mock.calls.map(([, body]) => body.state)).toEqual(['active', 'paused', 'active', 'finished']);
    const seqs = send.mock.calls.map(([, body]) => body.seq);
    expect([...seqs].sort((a, b) => a - b)).toEqual(seqs);
    expect(new Set(seqs).size).toBe(seqs.length);

    // Finished is final for this page: leaving sends nothing more.
    signal.leave();
    expect(send).toHaveBeenCalledTimes(4);
  });

  it('reports a batch it leaves as stopped, then follows the new batch', () => {
    signal.update(ENDPOINT, BATCH, active(30));
    signal.update(ENDPOINT, OTHER, active(0, 5));
    expect(send.mock.calls.map(([batch, body]) => [batch, body.state])).toEqual([[BATCH, 'active'], [BATCH, 'stopped'], [OTHER, 'active']]);

    // Closing the page is a stop too.
    signal.leave();
    expect(send.mock.calls.at(-1)).toEqual([OTHER, expect.objectContaining({ state: 'stopped' })]);
  });

  it('stops reporting when the server no longer tracks this device', async () => {
    const untracked = jest.fn();
    send.mockResolvedValue(false);
    signal = new ReminderSignal(send, untracked, () => now);
    signal.update(ENDPOINT, BATCH, active(0));
    await Promise.resolve();
    await Promise.resolve();
    expect(untracked).toHaveBeenCalledTimes(1);
  });
});
