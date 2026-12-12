import app from 'flarum/forum/app';
import PaginatedListState from 'flarum/common/states/PaginatedListState';
import type DialogMessageFlag from '../models/DialogMessageFlag';

/** Reported private messages, one per message, newest first: alongside flarum/flags' flagged posts. */
export default class MessageFlagListState extends PaginatedListState<DialogMessageFlag> {
  constructor() {
    super({}, 1, null);
  }

  /** How many lists show this state now: the dropdown while open, or the page. */
  shown = 0;

  get type(): string {
    return 'dialog-message-flags';
  }

  load(): Promise<void> {
    if (app.session.user?.attribute<number>('newMessageFlagCount')) {
      this.pages = [];
    }

    if (this.getPages().length > 0) {
      return Promise.resolve();
    }

    // Opening the list marks them seen, on the server too.
    return this.refresh().then(() => {
      app.session.user?.pushAttributes({ newMessageFlagCount: 0 });
    });
  }

  /** Reports have come or gone: start again from the first page, at once if the list is on screen. */
  invalidate(): void {
    this.generation++;
    this.pages = [];
    this.location = { page: 1 };
    this.initialLoading = false;
    this.loadingNext = false;

    if (this.shown > 0) {
      this.load().catch(() => {});
    }

    m.redraw();
  }
}
