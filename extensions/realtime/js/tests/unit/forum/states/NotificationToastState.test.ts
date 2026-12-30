import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';

import NotificationToastState from '../../../../src/forum/states/NotificationToastState';

const DURATION = 'flarum-realtime.notification-toast-dismiss-after';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

beforeEach(() => jest.useFakeTimers());

afterEach(() => jest.useRealTimers());

function notification() {
  return app.store.pushObject({ type: 'notifications', id: '1', attributes: { contentType: 'postMentioned' } } as any) as any;
}

describe('how long a toast stays', () => {
  test('is the number of seconds the admin chose', () => {
    app.forum.pushAttributes({ [DURATION]: 30 });
    const state = new NotificationToastState();

    state.push(notification());
    jest.advanceTimersByTime(29_000);
    expect(state.all()).toHaveLength(1);

    jest.advanceTimersByTime(1_000);
    expect(state.all()).toHaveLength(0);
  });

  test('0 turns toasts off', () => {
    app.forum.pushAttributes({ [DURATION]: 0 });
    const state = new NotificationToastState();

    state.push(notification());

    expect(state.all()).toHaveLength(0);
  });
});
