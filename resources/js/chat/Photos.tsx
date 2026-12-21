import { EyeOff, ImagePlus } from 'lucide-react';
import { useEffect, useState } from 'react';

import { chatApi } from '@/chat/api';
import { AttachmentPrivacy } from '@/chat/ChatPrivacy';
import { PrivatePlayer } from '@/chat/PrivatePlayer';
import { Button } from '@/components/ui/button';
import { libraryTerms } from '@/instance';

type Choice = { id: string; title: string; video: boolean };

/** The outcome of an attachment send. `canceled` means the guest stopped the upload, so no message was sent. */
export type SendOutcome = 'sent' | 'failed' | 'canceled';

/** Upload a file for a private message. Aborting `signal` stops the transfer before any message is sent. */
export async function uploadAttachment(thread: string, file: File, progress: (text: string) => void, signal: AbortSignal = new AbortController().signal): Promise<string> {
  progress('Preparing…');
  const { uploadMediaFile } = await import('@/media/uploadMediaFile');
  signal.throwIfAborted();
  const result = await uploadMediaFile({
    file, title: 'Private attachment', signal,
    destination: { kind: 'private', uploadBatch: crypto.randomUUID(), destination: null, chatConversation: thread },
    onProgress: (phase, percent) => progress(phase === 'preparing' ? 'Preparing…' : 'Uploading ' + Math.round(percent) + '%'),
  });
  if (!result.ulid) throw new Error('Upload incomplete');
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
      setError('Could not load uploads.');
    }
  }
  return <details className="mb-2 text-sm">
    <summary className="w-fit cursor-pointer font-medium"><ImagePlus size={16} className="mr-1 inline" />Share a photo or video</summary>
    <div className="my-2"><AttachmentPrivacy /></div>
    <div className="flex flex-wrap items-center gap-2">
      <label className="cursor-pointer rounded-md border p-2 has-focus-visible:ring">
        From device
        <input type="file" className="sr-only" accept="image/jpeg,image/png,image/webp,image/gif,image/avif,image/heic,image/heif,video/*" disabled={disabled}
          onChange={(e) => { choose(e.currentTarget.files?.[0] ?? null); e.currentTarget.value = ''; }} />
      </label>
      <Button size="sm" type="button" variant="outline" onClick={() => void load(1)}>My uploads</Button>
    </div>
    {page > 0 && <>
      <div className="my-2 grid max-h-48 grid-cols-4 gap-1 overflow-auto sm:grid-cols-6">
        {choices.map((choice) => <button key={choice.id} type="button" aria-pressed={choice === selected} disabled={disabled} onClick={() => choose(choice)}
          className="rounded border-2 border-transparent aria-pressed:border-primary">
          {choice.video && <span className="text-xs">Video</span>}
          <img src={'/api/chat/photos/' + choice.id} alt={choice.title || 'Uploaded photo'} loading="lazy" className="aspect-square w-full object-cover" />
        </button>)}
      </div>
      {choices.length === 0 && <p>No reviewed uploads yet.</p>}
      {page > 1 && <Button size="sm" type="button" variant="ghost" onClick={() => void load(page - 1)}>Previous</Button>}
      {more && <Button size="sm" type="button" variant="ghost" onClick={() => void load(page + 1)}>Next</Button>}
    </>}
    {selected && <div className="my-2 flex flex-wrap items-center gap-2">
      <span className="w-full wrap-anywhere">{selected instanceof File ? selected.name : selected.title || 'Selected upload'}</span>
      {uploadFailed && <p role="alert">Upload failed. Check your connection and try again.</p>}
      <Button type="button" className="h-auto min-h-11 max-w-full whitespace-normal wrap-anywhere" disabled={disabled} onClick={async () => {
        setUploadFailed(false);
        const outcome = await onSend(selected instanceof File ? selected : selected.id);
        if (outcome === 'failed') {
          setUploadFailed(true);
        } else {
          choose(null);
          setPage(0);
        }
      }}>{uploadFailed ? 'Retry sending to ' : 'Send to '}{recipient}</Button>
      <Button type="button" disabled={disabled} variant="ghost" onClick={() => choose(null)}>Cancel</Button>
    </div>}
    {error && <p role="alert">{error}</p>}
  </details>;
}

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
    <p><EyeOff className="mr-1 inline" size={14} />Privately shared</p>
    {missing ? <p>Attachment unavailable</p> : video === undefined ? <p>Loading…</p> : video ? <PrivatePlayer src={'/api/chat/messages/' + id + '/play/master.m3u8'} /> : <img loading="lazy" className="max-h-80 rounded object-contain" alt="Private photo" src={'/api/chat/messages/' + id + '/photo'} onError={() => setMissing(true)} />}
    <div className="flex flex-wrap gap-3">
      {Object.entries(links).map(([label, href]) => <a className="text-inherit underline" key={label} href={href}>Open {label === 'Library' ? name : label}</a>)}
      {save && <button type="button" className="underline" onClick={() => {
        setSave(false);
        setError('');
        void chatApi.copyPhoto(id).then(({ data }) => setLinks({ ...links, Library: data.url })).catch(() => {
          setSave(true);
          setError('Could not save the attachment. Please try again.');
        });
      }}>Keep a private copy in {name}</button>}
    </div>
    {error && <p role="alert">{error}</p>}
  </div>;
}
