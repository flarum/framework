import app from '../../forum/app';
import type { MetaInformation } from '../../common/Store';
import PaginatedListState, { type PaginatedListRequestParams } from '../../common/states/PaginatedListState';
import Notification from '../../common/models/Notification';

export default class NotificationListState extends PaginatedListState<Notification> {
  protected stale = false;

  /**
   * The latest request made through `withCounts()`, and the latest whose
   * counts are shown.
   */
  protected countsRequested = 0;
  protected countsShown = 0;

  constructor() {
    super({}, 1, null);
  }

  get type(): string {
    return 'notifications';
  }

  protected requestParams(): PaginatedListRequestParams {
    // The list shows no total, and counting a long history costs more than the page.
    return { ...this.params, page: { total: 0 } };
  }

  /**
   * Load the notifications, unless they already are and nothing has changed since.
   */
  load(): Promise<void> {
    if (this.stale || app.session.user?.newNotificationCount()) {
      this.stale = false;
      app.session.user?.pushAttributes({ newNotificationCount: 0 });

      // Unlike loading the next page, this replaces a request already on its way.
      return this.refresh();
    }

    if (this.pages.length > 0 || this.isInitialLoading()) {
      return Promise.resolve();
    }

    app.session.user?.pushAttributes({ newNotificationCount: 0 });

    return super.loadNext();
  }

  /**
   * Have the list load again when it is next opened, leaving one that is open
   * on screen.
   */
  invalidate(): void {
    this.stale = true;
  }

  /**
   * Make a request that also reads the notifications about the posts it reads,
   * and show the counts it answers with.
   */
  async withCounts<T extends { payload?: { meta?: MetaInformation } }>(request: () => Promise<T>): Promise<T> {
    const order = ++this.countsRequested;
    const response = await request();
    const { unreadNotificationCount, newNotificationCount } = response?.payload?.meta ?? {};
    const user = app.session.user;

    // Answers can arrive out of order, and an older one has older counts.
    if (user && unreadNotificationCount !== undefined && order > this.countsShown) {
      this.countsShown = order;

      if (unreadNotificationCount !== user.unreadNotificationCount()) this.invalidate();

      user.pushAttributes({ unreadNotificationCount, newNotificationCount });
      m.redraw();
    }

    return response;
  }

  /**
   * Mark all of the notifications as read.
   */
  markAllAsRead() {
    if (this.pages.length === 0) return;

    app.session.user?.pushAttributes({ unreadNotificationCount: 0 });
    // Answers still on their way have counts from before this.
    this.countsShown = this.countsRequested;

    this.pages.forEach((page) => {
      page.items.forEach((notification) => notification.pushAttributes({ isRead: true }));
    });

    return app.request({
      url: app.forum.attribute('apiUrl') + '/notifications/read',
      method: 'POST',
    });
  }

  /**
   * Delete all of the notifications for this user.
   */
  deleteAll() {
    if (this.pages.length === 0) return;

    app.session.user?.pushAttributes({ unreadNotificationCount: 0 });
    // Answers still on their way have counts from before this.
    this.countsShown = this.countsRequested;

    this.pages = [];

    return app.request({
      url: app.forum.attribute('apiUrl') + '/notifications',
      method: 'DELETE',
    });
  }
}
