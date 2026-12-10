/**
 * Format an ISO-8601 timestamp in the task's configured IANA timezone so the
 * admin sees the exact wall-clock run time regardless of their own browser
 * timezone.
 */
export function formatNextRunInTimezone(isoString: string | null, timezone: string): string {
  if (!isoString) return '—';

  const date = new Date(isoString);

  if (Number.isNaN(date.getTime())) return isoString;

  try {
    return new Intl.DateTimeFormat(undefined, {
      timeZone: timezone,
      year: 'numeric',
      month: 'short',
      day: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
      timeZoneName: 'short',
    }).format(date);
  } catch {
    return date.toISOString();
  }
}
