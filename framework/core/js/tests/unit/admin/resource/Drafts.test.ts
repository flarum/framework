import { jest } from '@jest/globals';
import Drafts from '../../../../src/admin/components/resource/Drafts';

describe('Drafts', () => {
  beforeEach(() => {
    jest.useFakeTimers();
  });

  afterEach(() => {
    jest.useRealTimers();
  });

  test('discard() with a test drops only the matching drafts', () => {
    const drafts = new Drafts();
    const commitName = jest.fn(async (value: string) => value);
    const commitEmail = jest.fn(async (value: string) => value);

    drafts.set('name', 'ali', commitName);
    drafts.set('email', 'example', commitEmail);
    drafts.discard((key) => key === 'name');

    expect(drafts.has('name')).toBe(false);
    expect(drafts.get('email', () => '')).toBe('example');

    jest.advanceTimersByTime(10_000);

    expect(commitName).not.toHaveBeenCalled();
    expect(commitEmail).toHaveBeenCalledTimes(1);
    expect(commitEmail).toHaveBeenCalledWith('example');
  });

  describe('when the same text is typed again while its first request is running', () => {
    async function retypedWhileCommitting() {
      const drafts = new Drafts();
      let settle!: () => void;
      const commit = jest.fn((value: string) => new Promise<void>((resolve) => (settle = resolve)));

      drafts.set('name', 'ab', commit);
      await jest.advanceTimersByTimeAsync(300);
      drafts.set('name', 'abc', commit);
      drafts.set('name', 'ab', commit);
      settle();
      await jest.advanceTimersByTimeAsync(0);

      return { drafts, commit };
    }

    test('the input keeps the typed text once the first request has settled', async () => {
      const { drafts } = await retypedWhileCommitting();

      expect(drafts.get('name', () => 'committed')).toBe('ab');
    });

    test('discard() still stops the second commit', async () => {
      const { drafts, commit } = await retypedWhileCommitting();

      drafts.discard();
      await jest.advanceTimersByTimeAsync(10_000);

      expect(commit).toHaveBeenCalledTimes(1);
    });
  });
});
