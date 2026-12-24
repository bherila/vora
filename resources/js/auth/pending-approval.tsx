import { createRoot } from 'react-dom/client';

import { ageVerificationMessage, getAgePolicy } from '@/auth/age-policy';
import { logoutDestination } from '@/auth/logout';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

import { EventJoiningNotice, getEventJoiningUrl } from './event-joining';

const mountEl = document.getElementById('pending-approval');

function PendingApprovalPage() {
  const joiningUrl = getEventJoiningUrl();
  const querySource = typeof window === 'undefined'
    ? ''
    : new URLSearchParams(window.location.search).get('source') || '';
  const dataSource = typeof mountEl === 'object' && mountEl !== null
    ? mountEl.getAttribute('data-source')
    : '';
  const source = querySource || dataSource || '';
  const sourceMessage = source === 'login'
    ? t('If you just logged in, your account is still waiting for admin approval.')
    : t('Your account is waiting for admin approval.');

  const handleLogout = async () => {
    let destination: string | null = null;
    try {
      destination = logoutDestination(await fetchWrapper.post('/logout', {}));
    } finally {
      window.location.href = destination ?? joiningUrl ?? '/login';
    }
  };

  return (
    <div className="flex min-h-screen flex-col items-center justify-center p-4">
      <Card className="w-full max-w-md">
        <CardHeader className="space-y-1 text-center">
          <CardTitle className="text-2xl font-bold">{t('Account Pending Approval')}</CardTitle>
          <CardDescription>
            {t('Your account is pending admin approval.')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <EventJoiningNotice stage="approval" />
          <p className="text-center text-sm text-muted-foreground">
            {sourceMessage} {t('Our team will review your account and notify you once approved.')}
          </p>
          <p className="text-center text-sm text-muted-foreground">
            {ageVerificationMessage(getAgePolicy())}
          </p>
          <Button asChild className="w-full"><a href="/pending-approval">{t('Check approval and continue')}</a></Button>
          <Button
            type="button"
            variant="outline"
            className="w-full"
            onClick={() => void handleLogout()}
          >
            {t('Log out')}
          </Button>
        </CardContent>
      </Card>
    </div>
  );
}

if (mountEl) {
  createRoot(mountEl).render(<PendingApprovalPage />);
}
