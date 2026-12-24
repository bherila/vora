import { useId } from 'react';

import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { UploadReminderControl } from '@/media/useUploadReminder';

interface UploadReminderOptInProps {
  reminder: UploadReminderControl;
  className?: string;
}

/**
 * "Remind me if uploading stops" for this device, shown while files upload.
 * Checking it may ask for notification permission, only then; refusing never
 * affects the upload. Hidden where the browser has no Web Push.
 */
export function UploadReminderOptIn({ reminder, className }: UploadReminderOptInProps) {
  const helpId = useId();
  if (reminder.status === 'unsupported' || reminder.status === 'loading') return null;

  if (reminder.status === 'denied') {
    return <p className={cn('text-[13px] text-muted-foreground', className)}>
      {t('Notifications are blocked for this site, so there is no reminder if uploading stops. Uploading continues.')}
    </p>;
  }

  const on = reminder.status === 'on';
  return <div className={cn('grid gap-0.5 text-sm', className)}>
    <label className="flex min-h-6 items-center gap-2">
      <input type="checkbox" checked={on} disabled={reminder.saving} aria-describedby={helpId}
        onChange={(event) => { void (event.target.checked ? reminder.enable() : reminder.disable()); }} />
      {t('Remind me on this device if uploading stops')}
    </label>
    <p id={helpId} className="pl-6 text-[13px] text-muted-foreground">
      {on
        ? t('One notification if nothing uploads for :delay_minutes minutes. It doesn’t name your files.', { delay_minutes: reminder.delayMinutes })
        : t('Sends one notification to this device. It doesn’t name your files.')}
    </p>
    {reminder.message && <p role="status" className="pl-6 text-[13px]">{reminder.message}</p>}
  </div>;
}
