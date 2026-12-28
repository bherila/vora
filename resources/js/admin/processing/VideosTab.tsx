import { Icon, Pill } from 'bwh-ui';
import { ChevronDown, Cloud, RotateCcw, Server } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { formatNumber, t, tc } from '@/lib/i18n';
import { formatBytes } from '@/media/types';
import { formatClock } from '@/media/videoTime';

import { messageOf, requestJson } from '../thumbnails/retry';
import { AllDone, Figures, Numbers, QueueRow, QueueRows, QueueSection, Strip, UploadedName } from './parts';
import { ago, clockTime, longDuration, secondsSince, shortDuration } from './time';
import type { QueuedVideo, ReadyVideo, Section, VideosStatus } from './types';

/** Rows of a section before "Show all". */
export const FIRST_ROWS = 10;

const RESTART_HELP = 'https://github.com/bherila/s3-hls-transcoder#workers';

const ATTENTION_GRID = 'md:grid-cols-[minmax(0,5fr)_minmax(0,5fr)_14.5rem]';
const QUEUE_GRID = 'md:grid-cols-[minmax(0,5fr)_minmax(0,5fr)_6.5rem_8.5rem]';

interface VideosTabProps {
  videos: VideosStatus;
  /** The server's time now, in milliseconds. */
  now: number;
  /** Asks for the page's status again after a change. */
  onChanged: () => void;
}

/** What to do about a failure, in plain words. The transcoder's own are below it. */
function failureText(video: QueuedVideo): string {
  const name = video.uploader;
  switch (video.failure?.reason) {
    case 'incomplete': return name === null ? t('The file is incomplete. The upload probably cut off.') : t('The file is incomplete. The upload probably cut off, so ask :name to upload it again.', { name });
    case 'no_video': return name === null ? t('There’s no video in this file.') : t('There’s no video in this file. Ask :name for the right one.', { name });
    case 'too_long': return t('The video is longer than the transcoder accepts. To allow it, raise MAX_SOURCE_DURATION_SECONDS there first.');
    case 'too_slow': return t('The transcoder couldn’t finish it in time. To allow it longer, raise ENCODE_TIMEOUT_SECONDS there first.');
    case 'unreadable': return t('The transcoder can’t read this file. It may be damaged, or in a format it doesn’t know.');
    default: return t('The transcoder couldn’t encode this file.');
  }
}

function waitingText(video: QueuedVideo, stopped: boolean, now: number): [string, string | null] {
  switch (video.state) {
    case 'copying': return [t('Copying for review'), t('The transcoder can’t see it yet')];
    case 'cloud_waiting': return [t('Waiting for a cloud machine'), null];
    case 'cloud_interrupted': return [t('The cloud machine was interrupted'), t('Another one may take over. If none does, the server encodes it.')];
    case 'cloud_finishing': return [t('Back from the cloud'), t('The server is putting it in place')];
    default:
  }
  if (stopped) return [t('Waiting for the transcoder'), null];
  if (video.failure !== null) {
    const time = clockTime(video.failure.failed_at, now);
    return [t('Waiting for its turn'), tc('Failed once at :time, trying again on its own|Failed :count times, last at :time, trying again on its own', video.failure.attempts, { time })];
  }
  return [t('Waiting for its turn'), t('On the transcoder’s next pass')];
}

function readyDetails(video: ReadyVideo): string {
  const details: string[] = [];
  if (video.duration_ms !== null) details.push(formatClock(video.duration_ms / 1000));
  if (video.width !== null && video.height !== null) {
    const edge = Math.min(video.width, video.height);
    details.push(edge >= 2160 ? '4K' : `${edge}p`);
  }
  if (video.fps !== null && video.fps > 31) details.push(t(':rate fps', { rate: formatNumber(video.fps, { maximumFractionDigits: 2 }) }));
  if (video.size_bytes !== null) details.push(formatBytes(video.size_bytes));
  return details.join(' · ');
}

function Lines({ first, second }: { first: ReactNode; second: ReactNode }) {
  return <div className="space-y-1"><div>{first}</div>{second !== null && <p className="text-ui-fg-muted">{second}</p>}</div>;
}

interface SectionListProps<T extends { id: number }> {
  id: string;
  title: string;
  note?: string;
  section: Section<T>;
  columns: readonly string[];
  grid: string;
  row: (item: T) => ReactNode;
}

function SectionList<T extends { id: number }>({ id, title, note, section, columns, grid, row }: SectionListProps<T>) {
  const [all, setAll] = useState(false);
  if (section.total === 0) return null;
  const shown = all ? section.items : section.items.slice(0, FIRST_ROWS);

  return (
    <QueueSection
      id={id}
      title={title}
      count={section.total}
      {...(note === undefined ? {} : { note })}
      action={section.items.length > FIRST_ROWS && (
        <Button type="button" size="sm" variant="secondary" aria-expanded={all} onClick={() => setAll(!all)}>
          {all ? t('Show fewer') : section.items.length < section.total ? tc('Show the first :count', section.items.length) : tc('Show all :count', section.total)}
        </Button>
      )}
    >
      <QueueRows labelledBy={id} columns={columns} grid={grid}>
        {shown.map((item) => <QueueRow key={item.id} grid={grid}>{row(item)}</QueueRow>)}
      </QueueRows>
    </QueueSection>
  );
}

interface AttentionRowProps {
  video: QueuedVideo;
  videos: VideosStatus;
  now: number;
  onChanged: () => void;
}

function AttentionRow({ video, videos, now, onChanged }: AttentionRowProps) {
  const [retry, setRetry] = useState<'no' | 'sending' | 'sent'>('no');
  const failure = video.state === 'failed' ? video.failure : null;

  const tryAgain = async (): Promise<void> => {
    setRetry('sending');
    try {
      const response = await requestJson('POST', `/api/admin/media/${video.id}/transcode-retry`, {});
      if (!response.ok) throw new Error(messageOf(response, t('Couldn’t send it to be tried again.')));
      setRetry('sent');
      onChanged();
    } catch (error) {
      setRetry('no');
      toast.error(error instanceof Error && error.message !== '' ? error.message : t('Couldn’t send it to be tried again.'));
    }
  };

  return (
    <>
      <UploadedName item={video} kind={video.clip ? 'clip' : 'video'} />
      <div className="min-w-0 space-y-1.5">
        <div>{failure !== null
          ? <Pill tone="alert">{tc('Stopped after :count try|Stopped after :count tries', failure.attempts)}</Pill>
          : <Pill tone="warn">{t('Waiting for :time', { time: longDuration(secondsSince(video.uploaded_at, now)) })}</Pill>}</div>
        <p className="text-ui-fg">
          {failure !== null ? failureText(video)
            : video.state === 'copy_stuck' ? t('The copy that the transcoder reads was never made.')
              : videos.ready.total > 0 ? t('Other videos have gone through since, and there’s no error to show.') : t('There’s no error to show.')}
        </p>
        {failure !== null && (
          <details className="group">
            <summary className="inline-flex min-h-11 cursor-pointer list-none items-center gap-1.5 font-medium text-ui-heading sm:min-h-7 [&::-webkit-details-marker]:hidden">
              <ChevronDown aria-hidden="true" className="size-4 group-open:rotate-180" />
              {t('What the transcoder said')}
            </summary>
            <div className="mt-1.5 space-y-2">
              <code className="block max-h-60 overflow-y-auto rounded-lg bg-ui-panel-hover px-3 py-2.5 text-xs whitespace-pre-wrap wrap-anywhere">{failure.error === '' ? t('Nothing') : failure.error}</code>
              <dl className="flex flex-wrap gap-x-5 gap-y-0.5 text-xs">
                {[
                  [t('Tries'), t(':attempts of :max', { attempts: failure.attempts, max: Math.max(failure.attempts, videos.max_attempts) })],
                  [t('Last try'), clockTime(failure.failed_at, now)],
                  [t('File'), [video.extension === '' ? '' : `.${video.extension}`, formatBytes(video.size_bytes)].filter(Boolean).join(', ')],
                  [t('Encoder'), failure.version],
                ].map(([label, value]) => <div key={label} className="flex gap-2"><dt className="text-ui-fg-muted">{label}</dt><dd>{value}</dd></div>)}
              </dl>
            </div>
          </details>
        )}
      </div>
      <div className="flex flex-wrap gap-2 md:justify-end">
        {video.url !== null && <Button asChild variant="outline"><a href={video.url}>{t('Open item')}</a></Button>}
        {retry === 'sent'
          ? <p role="status" className="inline-flex min-h-9 items-center gap-1.5 font-medium text-ui-ok"><Icon name="circle-check" />{t('Back in line')}</p>
          : <Button type="button" disabled={retry === 'sending'} onClick={() => void tryAgain()}><RotateCcw aria-hidden="true" />{t('Try again')}</Button>}
      </div>
    </>
  );
}

function WorkerStrip({ videos, now }: Pick<VideosTabProps, 'videos' | 'now'>) {
  const { worker } = videos;
  const silence = secondsSince(worker.seen_at, now);
  if (worker.state === 'stopped') {
    return (
      <Strip
        alert
        tone="alert"
        icon="plug"
        title={t('The transcoder hasn’t checked in for :time', { time: longDuration(silence) })}
        end={<Button asChild variant="outline"><a href={RESTART_HELP} target="_blank" rel="noreferrer">{t('How to restart it')}</a></Button>}
      >
        {t('New videos will wait until it’s running again. Nothing is lost, and videos that were already ready still play. Check that its service is running on the host.')}
      </Strip>
    );
  }
  const numbers = <Numbers items={[
    { label: t('Encoding'), value: videos.encoding.total },
    { label: t('Waiting'), value: videos.waiting.total },
    { label: t('Ready today'), value: videos.ready.total },
  ]} />;
  if (worker.state === 'unknown') {
    return (
      <Strip tone="accent" icon="plug" title={t('This page can’t tell whether the transcoder is running')} end={numbers}>
        {videos.read_failed ? t('Its files couldn’t be read.')
          : videos.read_at === null ? t('Its files haven’t been read yet. That takes a few seconds.')
            : t('It hasn’t written its status file. Update it to the latest version, and it does so on its next pass.')}
      </Strip>
    );
  }
  return (
    <Strip tone="ok" icon="circle-check" title={t('The transcoder is working')} end={numbers}>
      {t('It last checked in :ago.', { ago: ago(silence) })}
      {videos.usual_wait_seconds !== null && ` ${t('The usual wait today is :time.', { time: longDuration(videos.usual_wait_seconds) })}`}
    </Strip>
  );
}

export function VideosTab({ videos, now, onChanged }: VideosTabProps) {
  if (!videos.configured) {
    return <Strip tone="accent" icon="plug" title={t('Video encoding isn’t set up on this site')}>{t('It needs the transcoder and its output bucket (HLS_BUCKET).')}</Strip>;
  }
  const stopped = videos.worker.state === 'stopped';
  const unfinished = videos.attention.total + videos.encoding.total + videos.waiting.total;
  const [last] = videos.ready.items;

  return (
    <div className="space-y-6">
      {videos.read_failed && (
        <p role="alert" className="rounded-xl bg-ui-warn-tint px-4 py-3 text-sm text-ui-warn">
          {videos.read_at === null ? t('Couldn’t read the transcoder’s files, so this page can’t show failures or what is being encoded.')
            : t('Couldn’t read the transcoder’s files. What this shows of it is from :ago.', { ago: ago(secondsSince(videos.read_at, now)) })}
        </p>
      )}
      <WorkerStrip videos={videos} now={now} />
      {unfinished === 0 && !stopped && (
        <AllDone title={t('Every video is ready')}>
          {t('Nothing is waiting or stuck.')}
          {last !== undefined && ` ${t('The last one finished at :time.', { time: clockTime(last.ready_at, now) })}`}
        </AllDone>
      )}
      <SectionList
        id="videos-attention"
        title={t('Needs you')}
        note={t('These won’t finish by themselves')}
        section={videos.attention}
        columns={[t('Video'), t('What happened'), '']}
        grid={ATTENTION_GRID}
        row={(video) => <AttentionRow key={`${video.state}:${video.failure?.failed_at ?? ''}`} video={video} videos={videos} now={now} onChanged={onChanged} />}
      />
      <SectionList
        id="videos-encoding"
        title={t('Encoding now')}
        section={videos.encoding}
        columns={[t('Video'), t('Where it is'), t('File size'), t('Time')]}
        grid={QUEUE_GRID}
        row={(video) => (
          <>
            <UploadedName item={video} kind={video.clip ? 'clip' : 'video'} />
            {video.state === 'cloud'
              ? <Lines first={<Pill tone="accent"><Cloud aria-hidden="true" className="mr-1 inline size-3" />{t('In the cloud')}</Pill>} second={t('The server takes over if this fails')} />
              : <Lines first={<Pill tone="accent"><Server aria-hidden="true" className="mr-1 inline size-3" />{t('On the server')}</Pill>} second={null} />}
            <Figures items={[{ label: t('File size'), value: formatBytes(video.size_bytes) }, { label: t('Time'), value: t(':time so far', { time: shortDuration(secondsSince(video.since, now)) }) }]} />
          </>
        )}
      />
      <SectionList
        id="videos-waiting"
        title={t('Waiting')}
        note={t('Longest wait first')}
        section={videos.waiting}
        columns={[t('Video'), t('Where it is'), t('File size'), t('Time')]}
        grid={QUEUE_GRID}
        row={(video) => {
          const [first, second] = waitingText(video, stopped, now);
          return (
            <>
              <UploadedName item={video} kind={video.clip ? 'clip' : 'video'} />
              <Lines first={first} second={second} />
              <Figures items={[{ label: t('File size'), value: formatBytes(video.size_bytes) }, { label: t('Time'), value: shortDuration(secondsSince(video.uploaded_at, now)) }]} />
            </>
          );
        }}
      />
      <SectionList
        id="videos-ready"
        title={t('Ready in the last 24 hours')}
        section={videos.ready}
        columns={[t('Video'), t('Length and size'), t('Upload to ready'), t('Ready at')]}
        grid={QUEUE_GRID}
        row={(video) => (
          <>
            <UploadedName item={video} kind={video.clip ? 'clip' : 'video'} />
            <span className="tabular-nums">{readyDetails(video)}</span>
            <Figures items={[
              { label: t('Upload to ready'), value: video.ready_at === null ? '' : shortDuration(secondsSince(video.uploaded_at, Date.parse(video.ready_at))) },
              { label: t('Ready at'), value: clockTime(video.ready_at, now) },
            ]} />
          </>
        )}
      />
    </div>
  );
}
