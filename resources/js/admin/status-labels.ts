/**
 * The words admin pages show for review states and list filters. The API and
 * URLs keep their lowercase values; only what an admin reads changes here.
 */
const STATUS_LABELS: Record<string, string> = {
  // Review states (media, posts, comments, stories).
  pending: 'Pending',
  requested: 'Review requested',
  hidden: 'Hidden',
  approved: 'Approved',
  rejected: 'Rejected',
  // Abuse reports.
  open: 'Open',
  resolved: 'Resolved',
  dismissed: 'Dismissed',
  // Story publishing.
  draft: 'Draft',
  published: 'Published',
  // List filters.
  all: 'All',
  borders: 'Borders',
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
  if (distance <= 0) return 'looks identical';
  if (distance <= 8) return 'very close match';
  return 'close match';
}
