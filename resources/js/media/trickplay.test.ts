import { cueAt, parseThumbnails, tooltipLeft } from '@/media/trickplay';

const directory = '/api/media/9/hls/trickplay/';
const url = directory + 'thumbnails.vtt';
const first = '00:00:00.000 --> 00:00:02.000\n' + directory + 'sprite-0.jpg#xywh=0,0,160,90';
const second = '00:00:02.000 --> 01:02:03.500\nhttp://localhost' + directory + 'sprite-1.jpg#xywh=160,90,160,90';

it('finds the new tile on a boundary and the last tile at the exact end', () => {
  const cues = parseThumbnails(('WEBVTT\n\n1\n' + first + '\n\n' + second).replaceAll('\n', '\r\n'), url);
  expect(cues).toHaveLength(2);
  expect(cueAt(cues, -1)).toBeUndefined();
  expect(cueAt(cues, 0)).toBe(cues[0]);
  expect(cueAt(cues, 1.999)).toBe(cues[0]);
  expect(cueAt(cues, 2)).toEqual({
    start: 2, end: 3723.5, sprite: 'http://localhost' + directory + 'sprite-1.jpg', x: 160, y: 90, width: 160, height: 90,
  });
  expect(cueAt(cues, 3723.5)).toBe(cues[1]);
  expect(cueAt(cues, 3723.501)).toBeUndefined();
});

it('ignores malformed, overlapping, out-of-grid and foreign cues without filling gaps', () => {
  for (const bad of ['broken', first.replace('02.000', '00.000'), first.replace('160,90', '160,0'),
    first.replace('0,0,', '1600,0,'), first.replace(directory, 'https://evil.example' + directory),
    first.replace('/9/', '/8/'), first.replace('sprite-0', 'frame')]) {
    const cues = parseThumbnails('WEBVTT\n\n' + bad + '\n\n' + second + '\n\n' + first, url);
    expect(cues).toHaveLength(1);
    expect(cueAt(cues, 1)).toBeUndefined();
  }
  expect(parseThumbnails(first, url)).toEqual([]);
});

it('centres the tooltip and clamps both edges inside the player', () => {
  expect(tooltipLeft(0, 390, 168)).toBe(0);
  expect(tooltipLeft(195, 390, 168)).toBe(111);
  expect(tooltipLeft(390, 390, 168)).toBe(222);
  expect(tooltipLeft(90, 100, 168)).toBe(0);
});
