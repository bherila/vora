import { qrCode } from '@/lib/qr-code';

describe('qrCode', () => {
  it('draws the squares with the empty border scanners need', () => {
    const { size, path } = qrCode('https://photos.example.test/join/event/7KQM-2VXD-9HTR');
    // A QR code is 21 squares wide or more, in steps of 4, plus 4 empty ones on each side.
    expect((size - 8 - 21) % 4).toBe(0);
    const runs = [...path.matchAll(/M(\d+) (\d+)h(\d+)v1h-(\d+)z/g)].map((run) => run.slice(1).map(Number));
    expect(runs.map((run) => `M${run[0]} ${run[1]}h${run[2]}v1h-${run[3]}z`).join('')).toBe(path);
    // The top edge of the top left finder pattern: seven squares.
    expect(runs[0]).toEqual([4, 4, 7, 7]);
    expect(Math.max(...runs.map(([x = 0, , width = 0]) => x + width))).toBe(size - 4);
    expect(Math.max(...runs.map(([, y = 0]) => y))).toBe(size - 5);
  });
});
