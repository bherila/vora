/**
 * Translations. English sentences are the keys, as in Laravel's `__()`, and
 * the translations are in lang/; docs/localization.md has the rules.
 *
 * In any language but English the layout loads resources/js/lang/<locale>.ts
 * ahead of every other script, so t() also works in module-level constants.
 * Changing the language reloads the page. Sentences with elements in them are in
 * i18n-rich.ts, apart from this file so the service worker does not load React.
 */

type Messages = Record<string, string>;

declare global {
  interface Window {
    /** Set by resources/js/lang/*.ts. */
    voraMessages?: Messages;
  }
}

/** A missing value leaves nothing in its place. */
export type Params = Record<string, string | number | null | undefined>;

/** The sentence as translated, with its placeholders. */
export function lookup(key: string): string {
  return globalThis.window?.voraMessages?.[key] ?? key;
}

function fill(message: string, params: Params): string {
  return message.replace(/:([a-z][A-Za-z0-9_]*)/g, (placeholder, name: string) => (
    Object.hasOwn(params, name) ? String(params[name] ?? '') : placeholder
  ));
}

/** The page's language, from <html lang>: en, es, fr, zh-Hans or zh-Hant. */
export function pageLocale(): string {
  return globalThis.document?.documentElement.lang || 'en';
}

/**
 * The locale for dates and numbers: the browser's own when it is a regional
 * form of the page's language (en-GB, es-MX), so its date order is kept.
 */
export function formatLocale(): string {
  const page = pageLocale();
  const browser = globalThis.navigator?.language ?? '';
  // Chinese regions differ in script, so only the page can say which one.
  return page !== 'zh-Hans' && page !== 'zh-Hant' && browser.split('-')[0] === page ? browser : page;
}

/** The sentence in the page's language, with each `:name` replaced. */
export function t(key: string, params: Params = {}): string {
  return fill(lookup(key), params);
}

/** The translated form for a number, with its placeholders. */
export function pluralForm(key: string, count: number): string {
  const forms = lookup(key).split('|');
  if (forms.length === 1) return forms[0] ?? '';

  return (new Intl.PluralRules(pageLocale()).select(count) === 'one' ? forms[0] : forms[1]) ?? '';
}

/**
 * The sentence for a number: 'one form|other form', as in Laravel's
 * trans_choice(). `:count` is the number, written for the reader's locale.
 */
export function tc(key: string, count: number, params: Params = {}): string {
  return fill(pluralForm(key, count), { count: formatNumber(count), ...params });
}

export function formatNumber(value: number, options?: Intl.NumberFormatOptions): string {
  return new Intl.NumberFormat(formatLocale(), options).format(value);
}

/** Names joined as the language does it: "a, b and c" (British order, without the comma before "and"). */
export function formatList(items: readonly string[], type: 'conjunction' | 'disjunction' = 'conjunction'): string {
  return new Intl.ListFormat(pageLocale() === 'en' ? 'en-GB' : pageLocale(), { type }).format(items);
}
