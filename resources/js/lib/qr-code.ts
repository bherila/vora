import { encode } from 'uqr';

export interface QrCode {
  /** Width and height in squares, quiet zone included. */
  size: number;
  /** An SVG path of the dark squares, in a `0 0 size size` view box. */
  path: string;
}

/** The empty squares around the code that scanners need. */
const QUIET_ZONE = 4;

/** Draws text as a QR code that still reads with about 15% of it damaged, as on a printed card. */
export function qrCode(text: string): QrCode {
  const { data, size } = encode(text, { ecc: 'M', border: QUIET_ZONE });
  let path = '';
  data.forEach((row, y) => {
    for (let x = 0; x < row.length; x += 1) {
      if (!row[x]) continue;
      const start = x;
      while (row[x + 1]) x += 1;
      const width = x - start + 1;
      path += `M${start} ${y}h${width}v1h-${width}z`;
    }
  });
  return { size, path };
}
