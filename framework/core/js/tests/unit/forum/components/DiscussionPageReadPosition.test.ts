import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import DiscussionPage from '../../../../src/forum/components/DiscussionPage';
import type Discussion from '../../../../src/common/models/Discussion';
import type User from '../../../../src/common/models/User';
import { makeDiscussion, makeUser } from '../../../factory';
import RequestError from '../../../../src/common/utils/RequestError';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

// Jest fails the test if a rejection goes unhandled, which Node reports only
// once the microtask queue has drained.
const settle = () => new Promise((resolve) => setTimeout(resolve, 10));

describe('DiscussionPage read position', () => {
  test('a read position that fails to save is left for the next scroll to save', async () => {
    const page = Object.create(DiscussionPage.prototype) as DiscussionPage;

    // Already at this position, so only the read state is written.
    (page as any).near = 1;
    (page as any).discussion = {
      title: () => 'Discussion title',
      lastReadPostNumber: () => 0,
      save: () => Promise.reject(new RequestError(0, '', { url: '/api/discussions/1' } as any, {} as any)),
    };

    page.positionChanged(1, 5);

    await settle();
  });

  function pageOf(lastRead: number, hasUnreadPostNotifications: boolean) {
    const page: any = Object.create(DiscussionPage.prototype);
    const discussion = app.store.pushObject<Discussion>(
      makeDiscussion({ id: '1', attributes: { lastReadPostNumber: lastRead } })
    )!;
    const save = jest
      .spyOn(discussion, 'save')
      .mockResolvedValue({ payload: { meta: { unreadNotificationCount: 0, newNotificationCount: 0 } } } as any);

    page.near = 1;
    page.markIncludedPosts(Object.assign(discussion, { payload: { meta: { hasUnreadPostNotifications } } }));
    page.discussion = discussion;
    app.session.user = app.store.pushObject<User>(makeUser({ id: '1', attributes: { unreadNotificationCount: 1, newNotificationCount: 1 } }))!;

    return { page, save };
  }

  test('reading further updates the notification counts and reloads the list when next opened', async () => {
    const { page, save } = pageOf(2, false);
    const invalidate = jest.spyOn(app.notifications, 'invalidate');

    page.positionChanged(1, 5);
    await settle();

    expect(save).toHaveBeenCalledWith({ lastReadPostNumber: 5 });
    expect(app.session.user!.unreadNotificationCount()).toBe(0);
    expect(app.session.user!.newNotificationCount()).toBe(0);
    expect(invalidate).toHaveBeenCalledTimes(1);
  });

  test('a discussion read before with unread notifications about it saves the position again, once', async () => {
    const { page, save } = pageOf(5, true);

    page.positionChanged(1, 3);
    page.positionChanged(1, 4);
    await settle();

    expect(save).toHaveBeenCalledTimes(1);
    expect(save).toHaveBeenCalledWith({ lastReadPostNumber: 5 });
  });

  test('saving it again is retried after it fails', async () => {
    const { page, save } = pageOf(5, true);
    save.mockRejectedValueOnce(new RequestError(0, '', { url: '/api/discussions/1' } as any, {} as any));

    page.positionChanged(1, 3);
    await settle();
    page.positionChanged(1, 4);
    await settle();

    expect(save).toHaveBeenCalledTimes(2);
  });

  test('a discussion read before saves nothing without any, though others are unread', () => {
    const { page, save } = pageOf(5, false);

    page.positionChanged(1, 5);

    expect(save).not.toHaveBeenCalled();
  });
});
