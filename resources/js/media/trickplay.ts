import { safeSameOriginUrl } from '@/security/dom-url';

export interface ThumbnailCue {
  start: number;
  end: number;
  sprite: string;
  x: number;
  y: number;
  width: number;
  height: number;
}

function timestamp(value: string): number {
  const match = /^(\d{2,4}):([0-5]\d):([0-5]\d\.\d{3})$/.exec(value);
  return match ? Number(match[1]) * 3600 + Number(match[2]) * 60 + Number(match[3]) : NaN;
}

/** Only accept the transcoder's tile format and the current grant's proxy directory. */
export function parseThumbnails(body: string, trackUrl: string): ThumbnailCue[] {
  const track = safeSameOriginUrl(trackUrl);
  if (!track?.endsWith('/trickplay/thumbnails.vtt') || body.length > 512 * 1024) return [];
  const directory = new URL('.', track).href;
  const [header, ...blocks] = body.trim().split(/\r?\n\r?\n+/);
  if (header !== 'WEBVTT') return [];
  const cues: ThumbnailCue[] = [];
  for (const block of blocks) {
    const lines = block.split(/\r?\n/);
    const [from, to] = (lines.at(-2) ?? '').split(' --> ');
    const start = timestamp(from ?? '');
    const end = timestamp(to ?? '');
    if (!(start >= (cues.at(-1)?.end ?? 0) && end > start)) continue;
    const tile = /^(.+\/)sprite-(\d{1,4})\.jpg#xywh=(\d{1,4}),(\d{1,4}),(\d{1,4}),(\d{1,4})$/.exec(lines.at(-1) ?? '');
    if (!tile || safeSameOriginUrl(tile[1]) !== directory) continue;
    const x = Number(tile[3]), y = Number(tile[4]), width = Number(tile[5]), height = Number(tile[6]);
    if (!width || !height || width > 160 || height > 320 || x % width || y % height || x >= width * 10 || y >= height * 10) continue;
    cues.push({ start, end, sprite: directory + 'sprite-' + tile[2] + '.jpg', x, y, width, height });
  }
  return cues;
}

/** Half-open intervals except at the very end of the timeline. */
export function cueAt(cues: readonly ThumbnailCue[], seconds: number): ThumbnailCue | undefined {
  let low = 0, high = cues.length;
  while (low < high) {
    const middle = (low + high) >>> 1;
    if (cues[middle]!.start <= seconds) low = middle + 1;
    else high = middle;
  }
  const cue = cues[low - 1];
  return cue && (seconds < cue.end || (low === cues.length && seconds === cue.end)) ? cue : undefined;
}

export function tooltipLeft(position: number, width: number, tooltipWidth: number): number {
  return Math.max(0, Math.min(position - tooltipWidth / 2, width - tooltipWidth));
}
