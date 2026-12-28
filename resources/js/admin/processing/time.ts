import { formatLocale, formatNumber, pageLocale, t } from '@/lib/i18n';

type Unit = 'second' | 'minute' | 'hour' | 'day';

function amount(value: number, unit: Unit, unitDisplay: 'long' | 'short'): string {
  return formatNumber(value, { style: 'unit', unit, unitDisplay });
}

/** A length of time in its largest unit: "26 hours". Two days and more are in days. */
export function longDuration(seconds: number): string {
  const total = Math.max(0, seconds);
  if (total < 60) return amount(Math.floor(total), 'second', 'long');
  if (total < 3600) return amount(Math.floor(total / 60), 'minute', 'long');
  if (total < 172_800) return amount(Math.floor(total / 3600), 'hour', 'long');
  return amount(Math.floor(total / 86_400), 'day', 'long');
}

/** The same, short enough for a column: "3 hr 12 min". */
export function shortDuration(seconds: number): string {
  const total = Math.max(0, seconds);
  if (total < 60) return amount(Math.floor(total), 'second', 'short');
  if (total < 3600) return amount(Math.floor(total / 60), 'minute', 'short');
  if (total >= 172_800) return amount(Math.floor(total / 86_400), 'day', 'short');
  const minutes = Math.floor((total % 3600) / 60);
  const hours = amount(Math.floor(total / 3600), 'hour', 'short');
  return minutes === 0 ? hours : `${hours} ${amount(minutes, 'minute', 'short')}`;
}

/** "8 seconds ago". */
export function ago(seconds: number): string {
  const total = Math.max(0, seconds);
  const [value, unit]: [number, Unit] = total < 60 ? [total, 'second'] : total < 3600 ? [total / 60, 'minute'] : total < 172_800 ? [total / 3600, 'hour'] : [total / 86_400, 'day'];
  return new Intl.RelativeTimeFormat(pageLocale(), { numeric: 'always' }).format(-Math.floor(value), unit);
}

/** Seconds from a time on the server to `now`, both in milliseconds or ISO form. */
export function secondsSince(at: string | null, now: number): number {
  const then = at === null ? Number.NaN : Date.parse(at);
  return Number.isNaN(then) ? 0 : Math.max(0, (now - then) / 1000);
}

/** The time of day, with the date when it is not today. */
export function clockTime(at: string | null, now: number): string {
  if (at === null) return t('Unknown');
  const date = new Date(at);
  const today = new Date(now).toDateString() === date.toDateString();
  return new Intl.DateTimeFormat(formatLocale(), today ? { timeStyle: 'short' } : { dateStyle: 'medium', timeStyle: 'short' }).format(date);
}
