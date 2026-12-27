import { libraryTerms, moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';

export function AttachmentPrivacy() {
  return <p className="text-sm text-muted-foreground">
    {t('This chat is private. If someone reports a message, moderators can review it, its attachment and nearby text. Sharing an existing upload leaves its original audience unchanged. Screenshots and downloads can outlast the chat.')}
    {moduleEnabled('library') && <>{' '}{t('Where available, a private copy in :name also stays after the message expires.', { name: libraryTerms().name })}</>}
  </p>;
}

export function ChatPrivacy() {
  return <div className="text-sm text-muted-foreground">
    <p>{t('Unsaved messages disappear for both of you 12 hours after the recipient first views them.')}</p>
    <details>
      <summary className="w-fit cursor-pointer py-2 font-medium text-foreground">{t('Saving, copies and privacy')}</summary>
      <p className="mb-2">{t('Either person can save a message in chat for both of you. Unsaving a viewed message restarts the 12 hours for both of you. Reopening it won’t restart the timer.')}</p>
      <AttachmentPrivacy />
    </details>
  </div>;
}
