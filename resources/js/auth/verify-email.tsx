import { type FormEvent, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { logoutDestination } from '@/auth/logout';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

import { EventJoiningNotice, getEventJoiningUrl } from './event-joining';

interface VerificationStatus {
  email: string;
  verified: boolean;
}

export function VerifyEmailPage() {
  const joiningUrl = getEventJoiningUrl();
  const [status, setStatus] = useState('');
  const [loading, setLoading] = useState(false);
  const [verification, setVerification] = useState<VerificationStatus | null>(null);
  useEffect(() => {
    let active = true;
    void fetchWrapper.get('/email/verification-status').then((response) => {
      if (active) setVerification((response as { data: VerificationStatus }).data);
    }).catch(() => {
      // The resend and continue controls work without the address hint.
    });
    return () => { active = false; };
  }, []);

  const handleResend = async (e: FormEvent) => {
    e.preventDefault();
    setLoading(true);
    setStatus('');

    try {
      await fetchWrapper.post('/email/verification-notification', {});
      setStatus(t('Verification link sent! Please check your inbox.'));
    } catch {
      setStatus(t('Verification link sent! Please check your inbox.'));
    } finally {
      setLoading(false);
    }
  };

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
          <CardTitle className="text-2xl font-bold">{t('Verify Your Email')}</CardTitle>
          <CardDescription>
            {t('We\'ve sent a verification link to your email address. Please click the link to activate your account.')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <EventJoiningNotice stage="verify" />
          {verification && <p className="text-center text-sm">{tx('Sent to :value', { value: <strong className="break-all">{verification.email}</strong> })}</p>}
          {status && (
            <Alert>
              <AlertDescription>{status}</AlertDescription>
            </Alert>
          )}

          <p className="text-center text-sm text-muted-foreground">
            {t('Check your inbox and spam folder. If the address is wrong, correct it in your sign-in account and sign in again.')}
          </p>

          <Button asChild className="w-full"><a href="/email/verify">{t('I\'ve verified my email — continue')}</a></Button>

          <form onSubmit={(e) => void handleResend(e)}>
            <Button type="submit" variant="outline" className="w-full" disabled={loading}>
              {loading ? t('Sending...') : t('Resend Verification Email')}
            </Button>
          </form>

          <Button
            type="button"
            variant="ghost"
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

const mountEl = document.getElementById('verify-email');
if (mountEl) {
  createRoot(mountEl).render(<VerifyEmailPage />);
}
