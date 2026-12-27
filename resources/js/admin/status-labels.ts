import { t } from '@/lib/i18n';

/**
 * The words admin pages show for review states and list filters. The API and
 * URLs keep their lowercase values; only what an admin reads changes here.
 */
const STATUS_LABELS: Record<string, string> = {
  // Review states (media, posts, comments, stories).
  pending: t('Pending'),
  requested: t('Review requested'),
  hidden: t('Hidden'),
  approved: t('Approved'),
  rejected: t('Rejected'),
  // Abuse reports.
  open: t('Open'),
  resolved: t('Resolved'),
  dismissed: t('Dismissed'),
  // Story publishing.
  draft: t('Draft'),
  published: t('Published'),
  // List filters.
  all: t('All'),
  borders: t('Borders'),
};

/** A plain label for a status or filter value; unknown values are tidied, not hidden. */
export function statusLabel(value: string): string {
  const known = STATUS_LABELS[value];
  if (known !== undefined) return known;
  const words = value.replaceAll('_', ' ');
  return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * How alike two photos look, from the number of bits that differ between
 * their 256-bit visual fingerprints (PDQ). 0 is the same picture; the
 * cross-account search lists matches up to 15 by default.
 */
export function similarityLabel(distance: number): string {
  if (distance <= 0) return t('looks identical');
  if (distance <= 8) return t('very close match');
  return t('close match');
}
