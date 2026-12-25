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
});
