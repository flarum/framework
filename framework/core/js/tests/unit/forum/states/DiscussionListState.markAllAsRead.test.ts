import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from 'flarum/forum/app';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';
import Discussion from '../../../../src/common/models/Discussion';
import { makeDiscussion } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

beforeEach(() => {
  app.store.data = {};
});

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((r) => {
    resolve = r;
  });
  return { promise, resolve };
}

/**
 * `markAllAsRead()` must act on the list it was called for, not on whatever
 * `this` happens to hold once the request resolves. `DiscussionListState` is
 * shared across navigation — switching tags mid-request swaps `pages` on the
 * very same instance — so reading `getAllItems()` only in the `.then()`
 * callback would mark the *new* list's discussions as read on the client,
 * disagreeing with what the server was actually asked to mark.
 */
describe('DiscussionListState.markAllAsRead', () => {
  test('marks the discussions captured before the request was sent, not the ones in place when it resolves', async () => {
    const original = app.store.pushObject<Discussion>(makeDiscussion({ id: '1', attributes: { lastPostNumber: 5 } }))!;
    const swappedIn = app.store.pushObject<Discussion>(makeDiscussion({ id: '2', attributes: { lastPostNumber: 9 } }))!;

    const state = new DiscussionListState({});
    (state as any).pages = [{ number: 0, items: [original] }];

    const { promise, resolve } = deferred<any>();
    const requestSpy = jest.spyOn(app, 'request').mockReturnValue(promise);
    // Unfiltered, so the state refetches the user for the server's
    // `markedAllAsReadAt`; this test is only about which discussions get
    // marked read on the client, so the refetch is stubbed out.
    const findSpy = jest.spyOn(app.store, 'find').mockReturnValue(Promise.resolve(null) as any);

    const result = state.markAllAsRead();

    // The reader navigates to a different list while the request is still in
    // flight — the same state object now holds different discussions.
    (state as any).pages = [{ number: 0, items: [swappedIn] }];

    resolve({});
    await result;

    expect(original.lastReadPostNumber()).toBe(5);
    expect(swappedIn.lastReadPostNumber()).toBeUndefined();

    requestSpy.mockRestore();
    findSpy.mockRestore();
  });

  test('also captures the post numbers before the request, so a realtime reply mid-request is not shown as read', async () => {
    const discussion = app.store.pushObject<Discussion>(makeDiscussion({ id: '1', attributes: { lastPostNumber: 5 } }))!;

    const state = new DiscussionListState({});
    (state as any).pages = [{ number: 0, items: [discussion] }];

    const { promise, resolve } = deferred<any>();
    const requestSpy = jest.spyOn(app, 'request').mockReturnValue(promise);
    const findSpy = jest.spyOn(app.store, 'find').mockReturnValue(Promise.resolve(null) as any);

    const result = state.markAllAsRead();

    // A new reply lands while the request is in flight: the post number climbs
    // on the very discussion that was captured, but the server was only asked
    // to mark it read up to post 5.
    discussion.pushAttributes({ lastPostNumber: 9 });

    resolve({});
    await result;

    expect(discussion.lastReadPostNumber()).toBe(5);

    requestSpy.mockRestore();
    findSpy.mockRestore();
  });

  test('preserves a newer read position when the bulk response arrives', async () => {
    const discussion = app.store.pushObject<Discussion>(
      makeDiscussion({ id: '1', attributes: { lastPostNumber: 5, lastReadPostNumber: 2 } })
    )!;
    const state = new DiscussionListState({ filter: { author: 'sarah' } });
    (state as any).pages = [{ number: 0, items: [discussion] }];
    const { promise, resolve } = deferred<any>();
    const requestSpy = jest.spyOn(app, 'request').mockReturnValue(promise);

    try {
      const result = state.markAllAsRead();
      discussion.pushAttributes({ lastPostNumber: 9, lastReadPostNumber: 9 });
      resolve({});
      await result;

      expect(discussion.lastReadPostNumber()).toBe(9);
    } finally {
      requestSpy.mockRestore();
    }
  });

  test('a lone unread filter is treated as "everything" and refetches the user', async () => {
    const state = new DiscussionListState({ q: 'is:unread' } as any);
    (state as any).pages = [{ number: 0, items: [] }];

    const { promise, resolve } = deferred<any>();
    const requestSpy = jest.spyOn(app, 'request').mockReturnValue(promise);
    const findSpy = jest.spyOn(app.store, 'find').mockReturnValue(Promise.resolve(null) as any);

    const result = state.markAllAsRead();
    resolve({});
    await result;

    // `is:unread` singles out every unread discussion, which is the whole
    // forum recorded as one timestamp — so the client refetches the user to
    // pick up the server's `markedAllAsReadAt` rather than guessing it.
    expect(findSpy).toHaveBeenCalledWith('users', app.session.user!.id()!);

    requestSpy.mockRestore();
    findSpy.mockRestore();
  });

  test('a genuinely filtered list does not refetch the user', async () => {
    const state = new DiscussionListState({ filter: { tag: 'foo' } } as any);
    (state as any).pages = [{ number: 0, items: [] }];

    const { promise, resolve } = deferred<any>();
    const requestSpy = jest.spyOn(app, 'request').mockReturnValue(promise);
    const findSpy = jest.spyOn(app.store, 'find').mockReturnValue(Promise.resolve(null) as any);

    const result = state.markAllAsRead();
    resolve({});
    await result;

    expect(findSpy).not.toHaveBeenCalled();

    requestSpy.mockRestore();
    findSpy.mockRestore();
  });

  test('a filtered list refetches the user for the counts while there are unread notifications', async () => {
    app.session.user!.pushAttributes({ unreadNotificationCount: 1 });
    const state = new DiscussionListState({ filter: { tag: 'foo' } } as any);
    (state as any).pages = [{ number: 0, items: [] }];

    const requestSpy = jest.spyOn(app, 'request').mockResolvedValue({} as any);
    const findSpy = jest.spyOn(app.store, 'find').mockResolvedValue(null as any);
    const invalidateSpy = jest.spyOn(app.notifications, 'invalidate');

    try {
      await state.markAllAsRead();

      expect(findSpy).toHaveBeenCalledWith('users', app.session.user!.id()!);
      expect(invalidateSpy).toHaveBeenCalledTimes(1);
    } finally {
      app.session.user!.pushAttributes({ unreadNotificationCount: 0 });
      [requestSpy, findSpy, invalidateSpy].forEach((spy) => spy.mockRestore());
    }
  });
});
