import { libraryTerms, moduleEnabled } from '@/instance';

export function AttachmentPrivacy() {
  return <p className="text-sm text-muted-foreground">
    This chat is private. If someone reports a message, moderators can review it, its attachment and nearby text.
    Sharing an existing upload leaves its original audience unchanged. Screenshots and downloads can outlast the chat.
    {moduleEnabled('library') && <> Where available, a private copy in {libraryTerms().name} also stays after the message expires.</>}
  </p>;
}

export function ChatPrivacy() {
  return <div className="text-sm text-muted-foreground">
    <p>Unsaved messages disappear for both of you 12 hours after the recipient first views them.</p>
    <details>
      <summary className="w-fit cursor-pointer py-2 font-medium text-foreground">Saving, copies and privacy</summary>
      <p className="mb-2">Either person can save a message in chat for both of you. Unsaving a viewed message restarts the 12 hours for both of you. Reopening it won’t restart the timer.</p>
      <AttachmentPrivacy />
    </details>
  </div>;
}
