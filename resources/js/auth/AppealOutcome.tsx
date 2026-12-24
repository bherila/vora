import { Alert, AlertDescription } from '@/components/ui/alert';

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
          An administrator reviewed your appeal on{' '}
          <time dateTime={reviewedAt}>{new Date(reviewedAt).toLocaleDateString(undefined, { dateStyle: 'long' })}</time>.
          {' '}{sanction === 'ban' ? 'The ban stays in place.' : 'The restrictions below stay in place.'} You can send a new appeal
          if there is something more they should know.
        </p>
      </AlertDescription>
    </Alert>
  );
}
