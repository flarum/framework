import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';

import { logInAgain, userChannelRefused } from '../../../../src/forum/utils/sessionEnded';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => {
  app.alerts.clear();
  jest.restoreAllMocks();
});

const alerts = () => Object.values(app.alerts.getActiveAlerts());

describe('a refused user channel', () => {
  test('tells the user their session has ended', () => {
    userChannelRefused({ status: 403 });

    expect(alerts()).toHaveLength(1);
    expect(alerts()[0].attrs.type).toBe('error');
  });

  test('is told once, however often the page reconnects', () => {
    userChannelRefused({ status: 403 });
    userChannelRefused({ status: 403 });

    expect(alerts()).toHaveLength(1);
  });

  test('is told again once the earlier notice was dismissed', () => {
    userChannelRefused({ status: 403 });
    app.alerts.clear();
    userChannelRefused({ status: 403 });

    expect(alerts()).toHaveLength(1);
  });

  test.each([[{ status: 500 }], [{ status: 0 }], [{}], [undefined]])('ignores other failures (%p)', (error) => {
    userChannelRefused(error as any);

    expect(alerts()).toHaveLength(0);
  });
});

describe('logging in again', () => {
  test('fetches a fresh CSRF token before opening the login form', async () => {
    const order: string[] = [];
    jest.spyOn(app, 'request').mockImplementation((() => {
      order.push('request');
      return Promise.resolve({});
    }) as any);
    jest.spyOn(app.modal, 'show').mockImplementation((() => order.push('modal')) as any);

    await logInAgain();

    expect(order).toEqual(['request', 'modal']);
    expect((app.request as any).mock.calls[0][0]).toMatchObject({ method: 'GET', url: app.forum.attribute('apiUrl') });
  });

  test('leaves a login form that fails to load to the modal manager, which reports it', async () => {
    const error = new Error('ChunkLoadError');
    jest.spyOn(app, 'request').mockImplementation((() => Promise.resolve({})) as any);
    const show = jest.spyOn(app.modal, 'show').mockImplementation(() => Promise.reject(error));

    await expect(logInAgain()).resolves.toBeUndefined();

    await expect(show.mock.results[0].value).rejects.toBe(error);
  });

  test('reloads the page when the token cannot be fetched, rather than open a form that would fail', async () => {
    jest.spyOn(app, 'request').mockImplementation((() => Promise.reject(new Error('offline'))) as any);
    const show = jest.spyOn(app.modal, 'show').mockImplementation((() => {}) as any);
    const reload = jest.fn();
    const location = window.location;
    Object.defineProperty(window, 'location', { configurable: true, value: { ...location, reload } });

    try {
      await logInAgain();
    } finally {
      Object.defineProperty(window, 'location', { configurable: true, value: location });
    }

    expect(show).not.toHaveBeenCalled();
    expect(reload).toHaveBeenCalled();
  });
});
