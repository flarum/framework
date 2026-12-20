import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';
import NotificationListState from '../../../../src/forum/states/NotificationListState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

// The list shows no total, and counting a long notification history costs
// more than the page itself.
describe('the notification list', () => {
  test('asks the API not to count every notification, on every page', async () => {
    const find = jest.spyOn(app.store, 'find').mockResolvedValue(Object.assign([], { payload: { data: [], meta: { page: { limit: 20 } } } }) as any);
    const state = new NotificationListState();

    await (state as any).loadPage(1);
    await (state as any).loadPage(2);

    expect((find.mock.calls[0][1] as any).page).toEqual({ total: 0, offset: 0 });
    expect((find.mock.calls[1][1] as any).page).toEqual({ total: 0, offset: 20, limit: 20 });
  });
});
