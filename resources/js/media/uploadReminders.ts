import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import type { GridTile, UploadNotice } from '@/media/useUploadGrid';
import { currentBrowserPushSubscription, isWebPushSupported, subscribeBrowserToWebPush } from '@/push';

/**
 * Opt-in reminders for interrupted uploads (docs/media/upload-draft-review.md).
 * The owner turns them on for this device; while they are on, the page
 * reports each batch to the server: a state and two counts, at most once a
 * minute plus each state change. The server sends one push if a transfer
 * stops moving. Nothing here names a file, a place or a person.
 */

export type ReminderState = 'active' | 'paused' | 'stopped' | 'finished';

export interface ReminderReport {
  state: ReminderState;
  /** Files still to check or send, counting failures that resume on their own. */
  remaining: number;
  /** Sum of per-file percentages: it grows only while bytes move. */
  progress: number;
}

/** Progress reports per batch: at most one a minute. State changes go at once. */
export const REMINDER_REPORT_INTERVAL_MS = 60_000;

const SENDING: ReadonlySet<GridTile['status']> = new Set(['checking', 'waiting', 'preparing', 'uploading']);

/** What the page tells the server about a batch: counts only. */
export function reminderReport(tiles: readonly GridTile[], notice: UploadNotice, finished: boolean): ReminderReport {
  let remaining = 0;
  let progress = 0;
  for (const tile of tiles) {
    if (tile.status === 'uploaded') progress += 100;
    else if (tile.status === 'preparing' || tile.status === 'uploading') progress += Math.max(0, Math.min(100, Math.round(tile.progress)));
    if (SENDING.has(tile.status) || (tile.status === 'failed' && tile.failure === 'transient' && tile.file !== null)) remaining++;
  }
  const state: ReminderState = finished || remaining === 0 ? 'finished'
    : notice === 'sign-in' || notice === 'account' || notice === 'destination' ? 'paused' : 'active';
  return { state, remaining, progress };
}

function csrfToken(): string {
  return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

/**
 * One report. `keepalive` lets a report sent while the page is closing
 * still arrive. False when the server no longer tracks this device.
 */
export async function postReminderReport(batch: string, body: ReminderReport & { endpoint: string; seq: number }): Promise<boolean> {
  const response = await fetch(`/api/uploads/batches/${encodeURIComponent(batch)}/reminder`, {
    method: 'POST',
    keepalive: true,
    credentials: 'include',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrfToken() },
    body: JSON.stringify(body),
  });
  if (!response.ok) return true;
  const data = await response.json().catch(() => null) as { data?: { tracking?: boolean } } | null;
  return data?.data?.tracking !== false;
}

type Send = (batch: string, body: ReminderReport & { endpoint: string; seq: number }) => Promise<boolean>;

interface Sent extends ReminderReport { at: number }

/**
 * Coalesces reports: the first "active" report of a batch starts tracking,
 * a state change is sent at once, and progress at most once an interval.
 * Leaving a batch (a new batch, Start over, discard, closing the page) while
 * it is still tracked reports it stopped. Reports nothing while off.
 */
export class ReminderSignal {
  private batch: string | null = null;
  private endpoint: string | null = null;
  private sent: Sent | null = null;
  private latest: ReminderReport | null = null;
  private timer: ReturnType<typeof setTimeout> | undefined;
  private seq = 0;

  constructor(
    private readonly send: Send,
    private readonly onUntracked: () => void = () => {},
    private readonly now: () => number = () => Date.now(),
    private readonly interval = REMINDER_REPORT_INTERVAL_MS,
  ) {}

  /** The current batch and its report; `endpoint` is null while reminders are off. */
  update(endpoint: string | null, batch: string, report: ReminderReport): void {
    if (endpoint === null) {
      this.reset();
      return;
    }
    if (this.batch !== batch || this.endpoint !== endpoint) {
      this.leave();
      this.batch = batch;
      this.endpoint = endpoint;
    }
    this.latest = report;
    if (this.sent === null) {
      if (report.state === 'active') this.emit(report);
      return;
    }
    if (report.state !== this.sent.state) {
      this.emit(report);
      return;
    }
    if (report.state !== 'active' || !this.changed(report)) return;
    const wait = this.sent.at + this.interval - this.now();
    if (wait <= 0) this.emit(report);
    else if (this.timer === undefined) this.timer = setTimeout(() => this.flush(), wait);
  }

  /** The page is going away, or the batch was left: a tracked batch is stopped. */
  leave(): void {
    if (this.batch !== null && this.endpoint !== null && this.sent !== null && (this.sent.state === 'active' || this.sent.state === 'paused')) {
      this.emit({ state: 'stopped', remaining: this.sent.remaining, progress: this.sent.progress });
    }
    this.reset();
  }

  dispose(): void {
    this.reset();
  }

  private reset(): void {
    clearTimeout(this.timer);
    this.timer = undefined;
    this.batch = null;
    this.endpoint = null;
    this.sent = null;
    this.latest = null;
  }

  private flush(): void {
    this.timer = undefined;
    if (this.latest && this.sent && this.latest.state === this.sent.state && this.changed(this.latest)) this.emit(this.latest);
  }

  private changed(report: ReminderReport): boolean {
    return this.sent === null || report.progress !== this.sent.progress || report.remaining !== this.sent.remaining;
  }

  private emit(report: ReminderReport): void {
    if (this.batch === null || this.endpoint === null) return;
    clearTimeout(this.timer);
    this.timer = undefined;
    const at = this.now();
    this.seq = Math.max(at, this.seq + 1);
    this.sent = { ...report, at };
    const batch = this.batch;
    // Best effort: a lost report only means a reminder may come late or not at all.
    void this.send(batch, { endpoint: this.endpoint, seq: this.seq, ...report })
      .then((tracked) => { if (!tracked && this.batch === batch) { this.reset(); this.onUntracked(); } })
      .catch(() => {});
  }
}

export type ReminderStatus = 'unsupported' | 'loading' | 'off' | 'on' | 'denied';

export interface ReminderDevice {
  status: ReminderStatus;
  /** This device's push endpoint, when it is registered to this account. */
  endpoint: string | null;
  publicKey: string;
  delayMinutes: number;
}

interface DeviceResponse {
  data?: { public_key?: string | null; endpoint_registered?: boolean; enabled?: boolean; delay_minutes?: number };
}

const UNSUPPORTED: ReminderDevice = { status: 'unsupported', endpoint: null, publicKey: '', delayMinutes: 10 };

/**
 * Whether this device can get upload reminders and has them on. Reads the
 * existing subscription without registering the worker or asking anything.
 * Browsers without Web Push (ordinary Safari on iPhone) keep the bell and
 * foreground recovery.
 */
export async function readReminderDevice(): Promise<ReminderDevice> {
  if (!isWebPushSupported()) return UNSUPPORTED;
  const registration = await navigator.serviceWorker.getRegistration().catch(() => undefined);
  const subscription = await registration?.pushManager.getSubscription().catch(() => null) ?? null;
  const query = subscription ? `?endpoint=${encodeURIComponent(subscription.endpoint)}` : '';
  const response = await fetchWrapper.get(`/api/uploads/reminders${query}`) as DeviceResponse;
  const publicKey = response.data?.public_key ?? '';
  if (!publicKey) return UNSUPPORTED;
  const registered = subscription !== null && response.data?.endpoint_registered === true;
  const permission = Notification.permission;
  const on = registered && response.data?.enabled === true && permission === 'granted';
  return {
    status: on ? 'on' : permission === 'denied' ? 'denied' : 'off',
    endpoint: registered ? subscription.endpoint : null,
    publicKey,
    delayMinutes: response.data?.delay_minutes ?? 10,
  };
}

/**
 * Turn reminders on for this device. Call only from a click: it may ask for
 * notification permission. Reuses this account's subscription, or makes one.
 * Throws when permission is refused; uploading is never affected.
 */
export async function enableReminderDevice(device: ReminderDevice): Promise<ReminderDevice> {
  let endpoint = device.endpoint;
  if (endpoint === null) {
    await subscribeBrowserToWebPush(device.publicKey);
    endpoint = (await currentBrowserPushSubscription())?.endpoint ?? null;
    if (endpoint === null) throw new Error(t('Browser push subscription was incomplete.'));
  } else if (Notification.permission !== 'granted' && await Notification.requestPermission() !== 'granted') {
    throw new Error(t('Browser push permission was not granted.'));
  }
  await fetchWrapper.put('/api/uploads/reminders', { endpoint, enabled: true });
  return { ...device, status: 'on', endpoint };
}

/** Turn reminders off for this device. Other notifications stay as they are. */
export async function disableReminderDevice(device: ReminderDevice): Promise<ReminderDevice> {
  if (device.endpoint !== null) await fetchWrapper.put('/api/uploads/reminders', { endpoint: device.endpoint, enabled: false });
  return { ...device, status: 'off' };
}
