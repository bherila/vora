import { useCallback, useEffect, useState } from 'react';

import { t } from '@/lib/i18n';
import {
  disableReminderDevice,
  enableReminderDevice,
  postReminderReport,
  readReminderDevice,
  type ReminderDevice,
  reminderReport,
  ReminderSignal,
  type ReminderStatus,
} from '@/media/uploadReminders';
import type { GridTile, UploadNotice } from '@/media/useUploadGrid';

interface UseUploadReminderOptions {
  batch: string;
  tiles: readonly GridTile[];
  notice: UploadNotice;
  /** Submitted: nothing is left to send. */
  finished: boolean;
}

export interface UploadReminderControl {
  status: ReminderStatus;
  delayMinutes: number;
  saving: boolean;
  message: string;
  enable: () => Promise<void>;
  disable: () => Promise<void>;
}

/**
 * The upload page's opt-in reminder for this device, and its coalesced
 * report of the current batch while it is on. Never asks for permission by
 * itself, and nothing it does can hold up or fail an upload.
 */
export function useUploadReminder({ batch, tiles, notice, finished }: UseUploadReminderOptions): UploadReminderControl {
  const [device, setDevice] = useState<ReminderDevice>({ status: 'loading', endpoint: null, publicKey: '', delayMinutes: 10 });
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState('');
  const [signal] = useState(() => new ReminderSignal(postReminderReport, () => setDevice((current) => ({ ...current, status: 'off' }))));

  useEffect(() => {
    let alive = true;
    readReminderDevice()
      .then((next) => { if (alive) setDevice(next); })
      .catch(() => { if (alive) setDevice((current) => ({ ...current, status: 'unsupported' })); });
    return () => { alive = false; };
  }, []);

  const { state, remaining, progress } = reminderReport(tiles, notice, finished);
  const endpoint = device.status === 'on' ? device.endpoint : null;
  useEffect(() => {
    signal.update(endpoint, batch, { state, remaining, progress });
  }, [signal, endpoint, batch, state, remaining, progress]);

  // Closing or leaving the page is a deliberate stop, not an interruption.
  useEffect(() => {
    const leave = (): void => signal.leave();
    window.addEventListener('pagehide', leave);
    return () => {
      window.removeEventListener('pagehide', leave);
      signal.dispose();
    };
  }, [signal]);

  const enable = useCallback(async () => {
    setSaving(true);
    setMessage('');
    try {
      setDevice(await enableReminderDevice(device));
    } catch {
      const denied = typeof Notification !== 'undefined' && Notification.permission === 'denied';
      setDevice((current) => ({ ...current, status: denied ? 'denied' : 'off' }));
      setMessage(t('No reminder is set. Uploading continues.'));
    } finally {
      setSaving(false);
    }
  }, [device]);

  const disable = useCallback(async () => {
    setSaving(true);
    setMessage('');
    try {
      setDevice(await disableReminderDevice(device));
    } catch {
      setMessage(t('Could not turn off reminders. Try again.'));
    } finally {
      setSaving(false);
    }
  }, [device]);

  return { status: device.status, delayMinutes: device.delayMinutes, saving, message, enable, disable };
}
