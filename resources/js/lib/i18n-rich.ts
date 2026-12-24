import { createElement, Fragment, type ReactNode } from 'react';

import { formatNumber, lookup, pluralForm } from '@/lib/i18n';

type RichParams = Record<string, ReactNode | ((text: ReactNode) => ReactNode)>;

function rich(message: string, params: RichParams): ReactNode {
  const parts: ReactNode[] = [];
  const pattern = /<([a-z][a-z0-9]*)>(.*?)<\/\1>|:([a-z][A-Za-z0-9_]*)/g;
  let end = 0;
  for (const match of message.matchAll(pattern)) {
    const [whole, tag, inner = '', name = ''] = match;
    const value = params[tag ?? name];
    if (value === undefined && !Object.hasOwn(params, tag ?? name)) continue;
    parts.push(message.slice(end, match.index), typeof value === 'function' ? value(rich(inner, params)) : value);
    end = match.index + whole.length;
  }
  parts.push(message.slice(end));

  return createElement(Fragment, null, ...parts);
}

/**
 * A sentence with elements in it. `<a>text</a>` calls params.a with the text,
 * and `:name` may be an element: tx('Read <a>the guide</a>.', { a: (text) => <a href="/">{text}</a> }).
 */
export function tx(key: string, params: RichParams): ReactNode {
  return rich(lookup(key), params);
}

/** tx() for a number, choosing the form as tc() does. */
export function txc(key: string, count: number, params: RichParams = {}): ReactNode {
  return rich(pluralForm(key, count), { count: formatNumber(count), ...params });
}
