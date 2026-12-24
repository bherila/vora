import { Alert, AlertDescription } from '@/components/ui/alert';
import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';

interface EventJoinInitialData {
  eventJoin?: { continue_url?: string | null };
}

interface EventJoiningNoticeProps {
  stage: 'verify' | 'approval';
}

export function getEventJoiningUrl(): string | null {
  const url = readInitialData<EventJoinInitialData>().eventJoin?.continue_url;
  return typeof url === 'string' && /^\/events\/join\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(url) ? url : null;
}

export function EventJoiningNotice({ stage }: EventJoiningNoticeProps) {
  if (!getEventJoiningUrl()) return null;

  const message = stage === 'verify'
    ? t('Your Event link is saved in this browser. Verify your email, then complete account approval if required to continue.')
    : t('Your Event link is saved in this browser. After approval, continue below. A joining link does not grant access to a restricted Event; its organizer must add you.');

  return <Alert className="mb-4"><AlertDescription>{message}</AlertDescription></Alert>;
}
