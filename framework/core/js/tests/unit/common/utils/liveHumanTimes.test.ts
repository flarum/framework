import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import humanTime from '../../../../src/common/helpers/humanTime';
import humanTimeUtil from '../../../../src/common/utils/humanTime';
import liveHumanTimes from '../../../../src/common/utils/liveHumanTimes';

const MINUTE = 60 * 1000;

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.useRealTimers());

test('keeps times current, and lets a later render change them', () => {
  jest.useFakeTimers({ now: new Date('2026-01-01T12:00:00Z') });
  liveHumanTimes();

  const root = document.body.appendChild(document.createElement('div'));
  const render = (time: Date) => m.render(root, humanTime(time));
  const posted = new Date(Date.now() - 5 * MINUTE);

  render(posted);
  const before = root.textContent;

  jest.advanceTimersByTime(5 * MINUTE);
  expect(root.textContent).toBe(humanTimeUtil(posted));
  expect(root.textContent).not.toBe(before);

  render(new Date());
  expect(root.textContent).toBe(humanTimeUtil(new Date()));

  // The same words as the last render, though what they became is on screen.
  jest.advanceTimersByTime(5 * MINUTE);
  render(new Date());
  expect(root.textContent).toBe(humanTimeUtil(new Date()));
});
