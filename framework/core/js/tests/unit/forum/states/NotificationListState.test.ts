import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';
import type User from '../../../../src/common/models/User';
import { makeUser } from '../../../factory';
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

  test('loads again when next opened after being invalidated', async () => {
    const find = jest.spyOn(app.store, 'find').mockResolvedValue(Object.assign([], { payload: { data: [], meta: { page: { limit: 20 } } } }) as any);
    const state = new NotificationListState();

    await state.load();
    await state.load();
    expect(find).toHaveBeenCalledTimes(1);

    state.invalidate();
    await state.load();
    await state.load();
    expect(find).toHaveBeenCalledTimes(2);
  });

  test('replaces a request already on its way after being invalidated', async () => {
    const answers: ((items: any[]) => void)[] = [];
    jest
      .spyOn(app.store, 'find')
      .mockImplementation(() => new Promise((resolve) => answers.push((items) => resolve(Object.assign(items, { payload: { data: [], meta: {} } }) as any))));
    const state = new NotificationListState();

    const first = state.load();
    state.invalidate();
    const second = state.load();
    state.load();
    expect(answers).toHaveLength(2);

    const fresh = { id: () => '2' };
    answers[1]([fresh]);
    answers[0]([{ id: () => '1' }]);
    await Promise.all([first, second]);

    expect(state.getPages().flatMap((page) => page.items)).toEqual([fresh]);
  });

  test('shows the counts of the latest request, in whatever order they are answered', async () => {
    app.session.user = app.store.pushObject<User>(makeUser({ id: '1', attributes: { unreadNotificationCount: 3 } }))!;
    const state = new NotificationListState();
    const answers: (() => void)[] = [];
    const request = (unreadNotificationCount: number) =>
      state.withCounts(() => new Promise<any>((resolve) => answers.push(() => resolve({ payload: { meta: { unreadNotificationCount } } }))));

    const requests = [request(2), request(1)];
    answers[1]();
    await requests[1];
    answers[0]();
    await requests[0];

    expect(app.session.user!.unreadNotificationCount()).toBe(1);
  });

  test('an answer from before everything was marked as read does not bring its counts back', async () => {
    app.session.user = app.store.pushObject<User>(makeUser({ id: '1', attributes: { unreadNotificationCount: 3 } }))!;
    jest.spyOn(app, 'request').mockResolvedValue(undefined as any);
    const state: any = new NotificationListState();
    state.pages = [{ number: 1, items: [] }];
    let answer: (value: any) => void;
    const request = state.withCounts(() => new Promise((resolve) => (answer = resolve)));

    await state.markAllAsRead();
    answer!({ payload: { meta: { unreadNotificationCount: 2 } } });
    await request;

    expect(app.session.user!.unreadNotificationCount()).toBe(0);
  });
});
