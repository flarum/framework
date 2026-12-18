import { formatNextRunInTimezone } from '../../../../src/admin/utils/schedulerSchedule';

describe('schedulerSchedule', () => {
  test('formats next run in the given timezone', () => {
    expect(formatNextRunInTimezone(null, 'UTC')).toBe('—');
    expect(formatNextRunInTimezone('not-a-date', 'UTC')).toBe('not-a-date');
    expect(formatNextRunInTimezone('2026-12-11T16:00:00+00:00', 'Asia/Singapore')).toContain('2026');
    expect(formatNextRunInTimezone('2026-12-11T16:00:00+00:00', 'Invalid/Timezone')).toBe('2026-12-11T16:00:00.000Z');
  });
});
