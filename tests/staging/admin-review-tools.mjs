import { execFileSync } from 'node:child_process';

/** Bounded CLI operations against the disposable Docker stack, never a deployed target. */
export function docker(...args) {
  return execFileSync('docker', args, { encoding: 'utf8', timeout: 60_000 }).trim();
}
