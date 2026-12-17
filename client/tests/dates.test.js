import { formatFullDate, formatRelativeDate } from '../src/lib/dates';

describe('dates', () => {
  it('formats ISO dates and database-style dates the same way', () => {
    const iso = new Date(2026, 11, 16, 17, 13, 46).toISOString();

    expect(formatFullDate(iso)).toBe(formatFullDate('2026-12-16 17:13:46'));
    expect(formatFullDate(iso)).not.toContain('2026-12-16');
  });

  it('says how long ago a recent date was', () => {
    const fiveMinutesAgo = new Date(Date.now() - 5 * 60 * 1000).toISOString();

    expect(formatRelativeDate(fiveMinutesAgo)).toBe('5m ago');
    expect(formatRelativeDate('')).toBe('');
  });
});
