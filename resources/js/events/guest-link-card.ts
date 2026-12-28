import { qrCode } from '@/lib/qr-code';

const SVG = 'http://www.w3.org/2000/svg';

/** Draws the QR code on the sheet to print (resources/views/events/guest-link-card.blade.php). */
export function drawCard(): void {
  const holder = document.getElementById('qr-code');
  const url = holder?.dataset.url;
  if (holder && url) {
    const { size, path } = qrCode(url);
    const svg = document.createElementNS(SVG, 'svg');
    svg.setAttribute('viewBox', `0 0 ${size} ${size}`);
    svg.setAttribute('shape-rendering', 'crispEdges');
    svg.setAttribute('aria-hidden', 'true');
    const squares = document.createElementNS(SVG, 'path');
    squares.setAttribute('d', path);
    svg.append(squares);
    holder.replaceChildren(svg);
  }
  document.getElementById('print-card')?.addEventListener('click', () => window.print());
}

drawCard();
