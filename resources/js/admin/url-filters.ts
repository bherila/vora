/**
 * Admin list filters kept in the address, so a link (such as one from the work
 * queue) opens the list it names and a reload or browser Back keeps the view.
 */

/** The query parameter's value when it is one of `allowed`, otherwise `fallback`. */
export function readUrlFilter<T extends string>(name: string, allowed: readonly T[], fallback: T): T {
  const value = new URLSearchParams(window.location.search).get(name);
  return allowed.find((item) => item === value) ?? fallback;
}

/**
 * Records a filter in the address without reloading or adding a history entry.
 * The page's default is left out so its plain URL stays the canonical one;
 * other query parameters and the hash are kept.
 */
export function writeUrlFilter(name: string, value: string, fallback: string): void {
  const url = new URL(window.location.href);
  if (value === fallback) url.searchParams.delete(name);
  else url.searchParams.set(name, value);
  window.history.replaceState(window.history.state, '', url);
}

/** An account ID from the query string, or null when it is missing or not one. */
export function readUrlAccount(name = 'user_id'): number | null {
  const value = new URLSearchParams(window.location.search).get(name) ?? '';
  const id = Number(value);
  return /^[1-9]\d*$/.test(value) && Number.isSafeInteger(id) ? id : null;
}

/** The account's row and details on the Users page. */
export function accountHref(id: number): string {
  return `/admin/users#user-${id}`;
}
