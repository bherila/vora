import { readFileSync } from 'node:fs';

const css = readFileSync('resources/css/app.css', 'utf8');

/** The HSL tokens of the first rule that starts with `selector {` and sets --background. */
function tokens(selector: string): Record<string, number[]> {
  const rule = css.split(`\n${selector} {`).slice(1).map((rest) => rest.slice(0, rest.indexOf('\n}'))).find((body) => body.includes('--background:'));
  if (rule === undefined) throw new Error(`No theme tokens for ${selector}`);
  return Object.fromEntries([...rule.matchAll(/--([\w-]+): ([\d.]+) ([\d.]+)% ([\d.]+)%;/g)].map((m) => [m[1]!, rgb(Number(m[2]), Number(m[3]) / 100, Number(m[4]) / 100)]));
}

function rgb(h: number, s: number, l: number): number[] {
  return [0, 8, 4].map((n) => {
    const k = (n + h / 30) % 12;
    return l - s * Math.min(l, 1 - l) * Math.max(-1, Math.min(k - 3, 9 - k, 1));
  });
}

function luminance(color: number[]): number {
  const [r, g, b] = color.map((c) => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4)) as [number, number, number];
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(a: number[], b: number[]): number {
  const [low, high] = [luminance(a), luminance(b)].sort((x, y) => x - y) as [number, number];
  return (high + 0.05) / (low + 0.05);
}

const over = (top: number[], alpha: number, base: number[]): number[] => top.map((c, i) => c * alpha + base[i]! * (1 - alpha));

describe.each([['light', ':root'], ['dark', '.dark']])('%s theme text', (_name, selector) => {
  const theme = tokens(selector);

  it.each(['background', 'card', 'muted'])('gray and red text read at 4.5:1 on %s', (surface) => {
    expect(contrast(theme['muted-foreground']!, theme[surface]!)).toBeGreaterThanOrEqual(4.5);
    expect(contrast(theme['destructive-text']!, theme[surface]!)).toBeGreaterThanOrEqual(4.5);
  });

  it('red text reads at 4.5:1 on its own tint', () => {
    expect(contrast(theme['destructive-text']!, over(theme['destructive']!, 0.15, theme['background']!))).toBeGreaterThanOrEqual(4.5);
  });

  it('white text reads at 4.5:1 on a red fill', () => {
    expect(contrast([1, 1, 1], theme['destructive']!)).toBeGreaterThanOrEqual(4.5);
  });
});
