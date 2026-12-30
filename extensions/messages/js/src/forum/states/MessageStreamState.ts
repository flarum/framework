import app from 'flarum/common/app';
import PaginatedListState, { PaginatedListParams } from 'flarum/common/states/PaginatedListState';
import DialogMessage from '../../common/models/DialogMessage';

export interface MessageStreamParams extends PaginatedListParams {
  //
}

/**
 * The messages of one conversation, newest first, as pages of offsets from
 * the newest end. Opened from a permalink, the pages hold a block part-way
 * through and grow in both directions; otherwise they start at the newest end
 * and grow back.
 */
export default class MessageStreamState<P extends MessageStreamParams = MessageStreamParams> extends PaginatedListState<DialogMessage, P> {
  constructor(params: P, page: number = 1) {
    super(params, page, null);
  }

  get type(): string {
    return 'dialog-messages';
  }

  public getAllItems(): DialogMessage[] {
    return super.getAllItems();
  }

  /** Whether the newest messages are held, rather than a block further back. */
  atNewestEnd(): boolean {
    return this.hasItems() && !this.hasPrev();
  }

  holds(id: string): boolean {
    return this.getAllItems().some((message) => message.id() === id);
  }

  /**
   * Takes in a message just sent to the conversation.
   *
   * Every page held is now one further from the newest end, so the offsets
   * the next load is worked out from move with it. The message itself joins
   * the newest page when that is held; otherwise it arrives with the newer
   * messages when they are loaded, in order. The base push() appended a page
   * of its own, which the next load of older messages then skipped over.
   */
  push(message: DialogMessage): void {
    this.pages.forEach((page) => {
      const meta = 'payload' in page.items ? page.items.payload.meta?.page : undefined;

      if (meta && typeof meta.offset === 'number') meta.offset += 1;
    });

    if (this.atNewestEnd() && !this.holds(message.id()!)) this.pages[0].items.unshift(message);

    m.redraw();
  }

  /**
   * Lets go of a message that was deleted for good, push() in reverse: every
   * page further from the newest end than the one it was on is now one nearer,
   * so the next load starts where it should rather than skipping a message.
   * The page keeps its array, and with it what the server said about it.
   */
  remove(message: DialogMessage): void {
    const page = this.pages.find((pg) => pg.items.includes(message));

    if (!page) return;

    const offsetOf = (items: any) => ('payload' in items ? items.payload.meta?.page?.offset : undefined);
    const from = offsetOf(page.items);

    page.items.splice(page.items.indexOf(message), 1);

    if (typeof from !== 'number') return;

    this.pages.forEach((other) => {
      const meta = 'payload' in other.items ? (other.items as any).payload.meta?.page : undefined;

      if (meta && typeof meta.offset === 'number' && meta.offset > from) meta.offset -= 1;
    });
  }

  /**
   * Brings in what arrived while events were not being received, after a
   * reconnect: the newest page is fetched and whatever it holds that this
   * doesn't is taken in, oldest first. When none of it is held already, more
   * than a page arrived meanwhile, and the conversation starts over from its
   * newest end. Away from the newest end nothing is missing from what is
   * held, so there is nothing to fetch.
   */
  catchUp(): Promise<void> {
    if (!this.atNewestEnd()) return Promise.resolve();

    return this.loadPage(1)
      .then((results) => {
        const fresh = results.filter((message) => !this.holds(message.id()!));

        if (fresh.length && fresh.length === results.length) {
          this.pages = [];
          this.parseResults(1, results);

          return;
        }

        fresh.sort((a, b) => a.number() - b.number()).forEach((message) => this.push(message));
      })
      .catch(() => {
        // A background catch-up that failed leaves the conversation as it was.
      });
  }

  /**
   * Starts over from the newest messages. A refresh() of a conversation opened
   * from a permalink returns to the permalinked message instead.
   */
  loadNewest(): Promise<void> {
    const { near: _near, ...page } = this.params.page ?? {};

    this.params = { ...this.params, page };

    return this.refresh();
  }

  /** As many messages as the forum gives in one answer. */
  static REFRESH_BATCH = 50;

  /**
   * Fetches the messages held again, after a reconnect, for what changed on
   * them while events were not being received: likes, edits, deletions. One
   * that doesn't come back was deleted for good, and is let go of. They are asked
   * for by id, so each one held is fetched however the pages around it moved:
   * messages that arrived live, or meanwhile, or were deleted. The store takes
   * in what comes back, and the pages stay as they are. Messages that arrived
   * meanwhile are catchUp()'s to bring in.
   */
  refreshHeld(): Promise<void> {
    const { page: _page, include, filter, ...params } = this.requestParams() as any;
    const ids = this.getAllItems().map((message) => message.id()!);
    const batches: string[][] = [];

    for (let i = 0; i < ids.length; i += MessageStreamState.REFRESH_BATCH) {
      batches.push(ids.slice(i, i + MessageStreamState.REFRESH_BATCH));
    }

    return Promise.all(
      batches.map((batch) =>
        app.store
          .find<DialogMessage[]>(this.type, {
            ...params,
            ...(include ? { include: Array.isArray(include) ? include.join(',') : include } : {}),
            filter: { ...filter, id: batch.join(',') },
            page: { limit: batch.length },
          })
          .then((results) => {
            const returned = new Set(results.map((message) => message.id()));
            const raw = (results.payload?.data ?? []) as any[];

            batch.forEach((id) => {
              const message = app.store.getById<DialogMessage>(this.type, id);

              if (!message) return;

              if (!returned.has(id)) {
                this.remove(message);
                return;
              }

              // Deleted meanwhile: what it said isn't sent, and the store keeps
              // what it had.
              const attributes = raw.find((item) => item.id === id)?.attributes ?? {};
              if (message.isHidden() && !('contentHtml' in attributes)) message.pushAttributes({ contentHtml: null });
            });
          })
          .catch(() => {
            // A background refresh that failed leaves the messages as they were.
          })
      )
    ).then(() => {
      m.redraw();
    });
  }
}
