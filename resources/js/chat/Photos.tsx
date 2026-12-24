import { EyeOff, ImagePlus } from 'lucide-react';
import { useEffect, useState } from 'react';

import { ATTACHMENT_BODY, chatApi } from '@/chat/api';
import { AttachmentPrivacy } from '@/chat/ChatPrivacy';
import { PrivatePlayer } from '@/chat/PrivatePlayer';
import { Button } from '@/components/ui/button';
import { libraryTerms } from '@/instance';
import { t } from '@/lib/i18n';

type Choice = { id: string; title: string; video: boolean };

/** The outcome of an attachment send. `canceled` means the guest stopped the upload, so no message was sent. */
export type SendOutcome = 'sent' | 'failed' | 'canceled';

/** Upload a file for a private message. Aborting `signal` stops the transfer before any message is sent. */
export async function uploadAttachment(thread: string, file: File, progress: (text: string) => void, signal: AbortSignal = new AbortController().signal): Promise<string> {
  progress(t('Preparing…'));
  const { uploadMediaFile } = await import('@/media/uploadMediaFile');
  signal.throwIfAborted();
  const result = await uploadMediaFile({
    file, title: ATTACHMENT_BODY, signal,
    destination: { kind: 'private', uploadBatch: crypto.randomUUID(), destination: null, chatConversation: thread },
    onProgress: (phase, percent) => progress(phase === 'preparing' ? t('Preparing…') : t('Uploading :percent%', { percent: Math.round(percent) })),
  });
  if (!result.ulid) throw new Error(t('Upload incomplete'));
  return result.ulid;
}

export function AttachPhoto({ recipient, onSend, disabled }: { recipient: string; onSend: (photo: string | File) => Promise<SendOutcome>; disabled: boolean }) {
  const [choices, setChoices] = useState<Choice[]>([]);
  const [more, setMore] = useState(false);
  const [page, setPage] = useState(0);
  const [selected, setSelected] = useState<File | Choice | null>(null);
  const [uploadFailed, setUploadFailed] = useState(false);
  function choose(photo: File | Choice | null) {
    setUploadFailed(false);
    setSelected(photo);
  }
  const [error, setError] = useState('');
  async function load(next: number) {
    setError('');
    try {
      const response = await chatApi.photos(next);
      setChoices(response.data);
      setPage(next);
      setMore(response.more);
    } catch {
      setError(t('Could not load uploads.'));
    }
  }
  return <details className="mb-2 text-sm">
    <summary className="w-fit cursor-pointer font-medium"><ImagePlus size={16} className="mr-1 inline" />{t('Share a photo or video')}</summary>
    <div className="my-2"><AttachmentPrivacy /></div>
    <div className="flex flex-wrap items-center gap-2">
      <label className="cursor-pointer rounded-md border p-2 has-focus-visible:ring">
        {t('From device')}
        <input type="file" className="sr-only" accept="image/jpeg,image/png,image/webp,image/gif,image/avif,image/heic,image/heif,video/*" disabled={disabled}
          onChange={(e) => { choose(e.currentTarget.files?.[0] ?? null); e.currentTarget.value = ''; }} />
      </label>
      <Button size="sm" type="button" variant="outline" onClick={() => void load(1)}>{t('My uploads')}</Button>
    </div>
    {page > 0 && <>
      <div className="my-2 grid max-h-48 grid-cols-4 gap-1 overflow-auto sm:grid-cols-6">
        {choices.map((choice) => <button key={choice.id} type="button" aria-pressed={choice === selected} disabled={disabled} onClick={() => choose(choice)}
          className="rounded border-2 border-transparent aria-pressed:border-primary">
          {choice.video && <span className="text-xs">{t('Video')}</span>}
          <img src={'/api/chat/photos/' + choice.id} alt={choice.title || t('Uploaded photo')} loading="lazy" className="aspect-square w-full object-cover" />
        </button>)}
      </div>
      {choices.length === 0 && <p>{t('No reviewed uploads yet.')}</p>}
      {page > 1 && <Button size="sm" type="button" variant="ghost" onClick={() => void load(page - 1)}>{t('Previous')}</Button>}
      {more && <Button size="sm" type="button" variant="ghost" onClick={() => void load(page + 1)}>{t('Next')}</Button>}
    </>}
    {selected && <div className="my-2 flex flex-wrap items-center gap-2">
      <span className="w-full wrap-anywhere">{selected instanceof File ? selected.name : selected.title || t('Selected upload')}</span>
      {uploadFailed && <p role="alert">{t('Upload failed. Check your connection and try again.')}</p>}
      <Button type="button" className="h-auto min-h-11 max-w-full whitespace-normal wrap-anywhere" disabled={disabled} onClick={async () => {
        setUploadFailed(false);
        const outcome = await onSend(selected instanceof File ? selected : selected.id);
        if (outcome === 'failed') {
          setUploadFailed(true);
        } else {
          choose(null);
          setPage(0);
        }
      }}>{uploadFailed ? t('Retry sending to :other', { other: recipient }) : t('Send to :recipient', { recipient })}</Button>
      <Button type="button" disabled={disabled} variant="ghost" onClick={() => choose(null)}>{t('Cancel')}</Button>
    </div>}
    {error && <p role="alert">{error}</p>}
  </details>;
}

/** Where a shared item also lives, by the server's name for the link. */
const LINK_LABELS: Record<string, string> = {
  'Event gallery': t('Open Event gallery'),
  Gallery: t('Open Gallery'),
  Profile: t('Open Profile'),
};

export function PrivatePhoto({ id }: { id: string }) {
  const [links, setLinks] = useState<Record<string, string>>({});
  const [save, setSave] = useState(false);
  const [error, setError] = useState('');
  const [video, setVideo] = useState<boolean>();
  const [missing, setMissing] = useState(false);
  useEffect(() => {
    let active = true;
    void chatApi.photoLinks(id).then(({ data }) => {
      if (active) {
        setVideo(data.video);
        setLinks(data.links);
        setSave(data.can_save);
      }
    }).catch(() => setMissing(true));
    return () => { active = false; };
  }, [id]);
  const name = libraryTerms().name;
  return <div className="space-y-1 text-xs [&_p]:text-inherit">
    <p><EyeOff className="mr-1 inline" size={14} />{t('Privately shared')}</p>
    {missing ? <p>{t('Attachment unavailable')}</p> : video === undefined ? <p>{t('Loading…')}</p> : video ? <PrivatePlayer src={'/api/chat/messages/' + id + '/play/master.m3u8'} /> : <img loading="lazy" className="max-h-80 rounded object-contain" alt={t('Private photo')} src={'/api/chat/messages/' + id + '/photo'} onError={() => setMissing(true)} />}
    <div className="flex flex-wrap gap-3">
      {Object.entries(links).map(([label, href]) => <a className="text-inherit underline" key={label} href={href}>{label === 'Library' ? t('Open :name', { name }) : LINK_LABELS[label] ?? label}</a>)}
      {save && <button type="button" className="underline" onClick={() => {
        setSave(false);
        setError('');
        void chatApi.copyPhoto(id).then(({ data }) => setLinks({ ...links, Library: data.url })).catch(() => {
          setSave(true);
          setError(t('Could not save the attachment. Please try again.'));
        });
      }}>{t('Keep a private copy in :name', { name })}</button>}
    </div>
    {error && <p role="alert">{error}</p>}
  </div>;
}
