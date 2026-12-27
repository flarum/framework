import { jest } from '@jest/globals';
import Drafts from '../../../../src/admin/components/resource/Drafts';

describe('Drafts', () => {
  beforeEach(() => {
    jest.useFakeTimers();
  });

  afterEach(() => {
    jest.useRealTimers();
  });

  test('discard() drops only the matching drafts', () => {
    const drafts = new Drafts();
    const commit = jest.fn((value: string) => Promise.resolve(value));

    drafts.set('name', 'ali', commit);
    drafts.set('email', 'example', commit);
    drafts.discard((key) => key === 'name');

    expect(drafts.has('name')).toBe(false);
    expect(drafts.get('email', () => '')).toBe('example');

    jest.runAllTimers();

    expect(commit.mock.calls).toEqual([['example']]);
  });

  // An unhandled rejection would fail the test.
  test('a failed commit ends the draft', async () => {
    const drafts = new Drafts();

    drafts.set('name', 'ali', () => Promise.reject(new Error('500')));
    await jest.runAllTimersAsync();

    expect(drafts.has('name')).toBe(false);
  });

  test('text typed again while its first request runs is kept, and can still be discarded', async () => {
    const drafts = new Drafts();
    let settle!: () => void;
    const commit = jest.fn(() => new Promise<void>((resolve) => (settle = resolve)));

    drafts.set('name', 'ab', commit);
    await jest.runAllTimersAsync();
    drafts.set('name', 'ab', commit);
    settle();
    await jest.advanceTimersByTimeAsync(0);

    expect(drafts.get('name', () => 'committed')).toBe('ab');

    drafts.discard();
    await jest.runAllTimersAsync();

    expect(commit).toHaveBeenCalledTimes(1);
  });
});
