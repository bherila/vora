import { Alert, AlertDescription } from '@/components/ui/alert';
import { formatLocale, t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

interface AppealOutcomeProps {
  reviewedAt: string;
  sanction: 'ban' | 'restrictions';
}

/** What a person is told once an administrator has read their appeal and kept the sanction. */
export function AppealOutcome({ reviewedAt, sanction }: AppealOutcomeProps) {
  return (
    <Alert>
      <AlertDescription>
        <p>
          {tx('An administrator reviewed your appeal on :value.', { value: <time dateTime={reviewedAt}>{new Date(reviewedAt).toLocaleDateString(formatLocale(), { dateStyle: 'long' })}</time> })}{' '}{sanction === 'ban' ? t('The ban stays in place.') : t('The restrictions below stay in place.')}{' '}{t('You can send a new appeal if there is something more they should know.')}
        </p>
      </AlertDescription>
    </Alert>
  );
}
