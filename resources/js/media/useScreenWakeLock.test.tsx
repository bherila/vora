import { act, renderHook } from '@testing-library/react';

import { useScreenWakeLock } from './useScreenWakeLock';

class FakeSentinel extends EventTarget {
  released = false;
  readonly type = 'screen';
  release = jest.fn(async () => { this.drop(); });
  /** What the platform does on hide or in Low Power Mode. */
  drop(): void {
    if (this.released) return;
    this.released = true;
    this.dispatchEvent(new Event('release'));
  }
}

interface PendingRequest {
  grant: () => FakeSentinel;
  refuse: (error?: unknown) => void;
}

let visibility: DocumentVisibilityState = 'visible';

function setVisibility(state: DocumentVisibilityState): void {
  visibility = state;
  document.dispatchEvent(new Event('visibilitychange'));
}

/** iOS drops the lock as the page is hidden (app switch, lock button). */
function hide(sentinel?: FakeSentinel): void {
  setVisibility('hidden');
  sentinel?.drop();
}

function flush(): Promise<void> {
  return act(async () => {});
}

describe('useScreenWakeLock', () => {
  let sentinels: FakeSentinel[];
  let request: jest.Mock<Promise<FakeSentinel>, [string]>;

  /** Make the next requests wait for the test to grant or refuse them. */
  function holdRequests(): PendingRequest[] {
    const pending: PendingRequest[] = [];
    request.mockImplementation(() => new Promise((resolve, reject) => {
      pending.push({
        grant: () => { const sentinel = new FakeSentinel(); sentinels.push(sentinel); resolve(sentinel); return sentinel; },
        refuse: (error = new DOMException('Low power mode', 'NotAllowedError')) => reject(error),
      });
    }));
    return pending;
  }

  beforeEach(() => {
    sentinels = [];
    visibility = 'visible';
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
    request = jest.fn(async (_type: string) => { const sentinel = new FakeSentinel(); sentinels.push(sentinel); return sentinel; });
    Object.defineProperty(navigator, 'wakeLock', { configurable: true, value: { request } });
  });

  afterEach(() => { delete (navigator as { wakeLock?: unknown }).wakeLock; });

  it('is idle and requests nothing while inactive', async () => {
    const { result } = renderHook(() => useScreenWakeLock(false));
    await flush();
    expect(result.current).toBe('idle');
    expect(request).not.toHaveBeenCalled();
  });

  it('reports requesting until granted, then holds the lock and releases it when the work ends', async () => {
    const pending = holdRequests();
    const { result, rerender } = renderHook(({ active }) => useScreenWakeLock(active), { initialProps: { active: true } });
    expect(result.current).toBe('requesting');
    expect(request).toHaveBeenCalledWith('screen');

    await act(async () => { pending[0]!.grant(); });
    expect(result.current).toBe('held');

    rerender({ active: false });
    expect(sentinels[0]!.release).toHaveBeenCalledTimes(1);
    expect(result.current).toBe('idle');
  });

  it('reports unavailable without the Wake Lock API, and idle once the work ends', async () => {
    delete (navigator as { wakeLock?: unknown }).wakeLock;
    const { result, rerender } = renderHook(({ active }) => useScreenWakeLock(active), { initialProps: { active: true } });
    await flush();
    expect(result.current).toBe('unavailable');
    rerender({ active: false });
    expect(result.current).toBe('idle');
  });

  it('reports a refusal once and does not ask again until the page is hidden and shown', async () => {
    request.mockRejectedValueOnce(new DOMException('Low power mode', 'NotAllowedError'));
    const { result } = renderHook(() => useScreenWakeLock(true));
    await flush();
    expect(result.current).toBe('unavailable');
    expect(request).toHaveBeenCalledTimes(1);

    // Duplicate visibility events while still visible: no retry loop.
    await act(async () => { setVisibility('visible'); setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(1);
    expect(result.current).toBe('unavailable');

    await act(async () => { hide(); });
    expect(result.current).toBe('unavailable');
    await act(async () => { setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(2);
    expect(result.current).toBe('held');
  });

  it('reports a low-power release while visible and waits for the page to be shown again', async () => {
    const { result } = renderHook(() => useScreenWakeLock(true));
    await flush();
    expect(result.current).toBe('held');

    await act(async () => { sentinels[0]!.drop(); });
    expect(result.current).toBe('released');
    await act(async () => { setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(1);

    await act(async () => { hide(); setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(2);
    expect(result.current).toBe('held');
  });

  it('reacquires after each hide, without reporting a failure while hidden', async () => {
    const { result } = renderHook(() => useScreenWakeLock(true));
    await flush();
    for (let cycle = 0; cycle < 3; cycle++) {
      await act(async () => { hide(sentinels[cycle]); });
      expect(result.current).toBe('requesting');
      expect(request).toHaveBeenCalledTimes(cycle + 1);
      await act(async () => { setVisibility('visible'); });
      expect(result.current).toBe('held');
      expect(request).toHaveBeenCalledTimes(cycle + 2);
    }
  });

  it('reacquires when the release arrives after the page is shown again', async () => {
    const { result } = renderHook(() => useScreenWakeLock(true));
    await flush();
    await act(async () => { setVisibility('hidden'); setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(1);

    await act(async () => { sentinels[0]!.drop(); });
    expect(request).toHaveBeenCalledTimes(2);
    expect(result.current).toBe('held');
  });

  it('waits for the page to be visible before the first request', async () => {
    visibility = 'hidden';
    const { result } = renderHook(() => useScreenWakeLock(true));
    await flush();
    expect(request).not.toHaveBeenCalled();
    expect(result.current).toBe('requesting');
    await act(async () => { setVisibility('visible'); });
    expect(result.current).toBe('held');
  });

  it('makes one request at a time and ignores duplicate events while held', async () => {
    const pending = holdRequests();
    const { result } = renderHook(() => useScreenWakeLock(true));
    await act(async () => { setVisibility('visible'); setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(1);
    expect(result.current).toBe('requesting');

    await act(async () => { pending[0]!.grant(); });
    await act(async () => { setVisibility('visible'); setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(1);
    expect(result.current).toBe('held');
  });

  it('retries a refusal caused by hiding the page during the request', async () => {
    const pending = holdRequests();
    const { result } = renderHook(() => useScreenWakeLock(true));
    await act(async () => { hide(); setVisibility('visible'); pending[0]!.refuse(); });
    expect(request).toHaveBeenCalledTimes(2);
    expect(result.current).toBe('requesting');
    await act(async () => { pending[1]!.grant(); });
    expect(result.current).toBe('held');
  });

  it('never lets a stale lock overwrite the newer state', async () => {
    const { result } = renderHook(() => useScreenWakeLock(true));
    await flush();
    await act(async () => { hide(sentinels[0]); setVisibility('visible'); });
    expect(result.current).toBe('held');

    // A repeated release event from the replaced lock.
    await act(async () => { sentinels[0]!.dispatchEvent(new Event('release')); });
    expect(result.current).toBe('held');
    expect(request).toHaveBeenCalledTimes(2);
  });

  it('releases a grant that arrives after unmount', async () => {
    const pending = holdRequests();
    const { result, unmount } = renderHook(() => useScreenWakeLock(true));
    expect(result.current).toBe('requesting');
    unmount();

    const late = pending[0]!.grant();
    await flush();
    expect(late.release).toHaveBeenCalledTimes(1);
    await act(async () => { setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(1);
  });

  it('releases a late grant from an earlier batch without disturbing the later batch', async () => {
    const pending = holdRequests();
    const { result, rerender } = renderHook(({ active }) => useScreenWakeLock(active), { initialProps: { active: true } });
    rerender({ active: false });
    expect(result.current).toBe('idle');

    rerender({ active: true });
    expect(request).toHaveBeenCalledTimes(2);
    expect(result.current).toBe('requesting');
    await act(async () => { pending[1]!.grant(); });
    expect(result.current).toBe('held');

    const late = pending[0]!.grant();
    await flush();
    expect(late.release).toHaveBeenCalledTimes(1);
    expect(result.current).toBe('held');
  });

  it('ignores a late refusal from an earlier batch', async () => {
    const pending = holdRequests();
    const { result, rerender } = renderHook(({ active }) => useScreenWakeLock(active), { initialProps: { active: true } });
    rerender({ active: false });
    rerender({ active: true });
    await act(async () => { pending[1]!.grant(); });
    await act(async () => { pending[0]!.refuse(); });
    expect(result.current).toBe('held');
  });

  it('holds again for a later batch after releasing on completion', async () => {
    const { result, rerender } = renderHook(({ active }) => useScreenWakeLock(active), { initialProps: { active: true } });
    await flush();
    expect(result.current).toBe('held');
    rerender({ active: false });
    expect(sentinels[0]!.release).toHaveBeenCalledTimes(1);
    expect(result.current).toBe('idle');

    // The released lock's event cannot touch the idle state either.
    await act(async () => { setVisibility('visible'); });
    expect(request).toHaveBeenCalledTimes(1);

    rerender({ active: true });
    await flush();
    expect(request).toHaveBeenCalledTimes(2);
    expect(result.current).toBe('held');
    expect(sentinels[1]!.release).not.toHaveBeenCalled();
  });
});
