import type Mithril from 'mithril';

import app from '../../forum/app';
import Page, { IPageAttrs } from '../../common/components/Page';
import ItemList from '../../common/utils/ItemList';
import DiscussionHero from './DiscussionHero';
import DiscussionListPane from './DiscussionListPane';
import SplitDropdown from '../../common/components/SplitDropdown';
import listItems from '../../common/helpers/listItems';
import DiscussionControls from '../utils/DiscussionControls';
import saveReadPosition from '../utils/saveReadPosition';
import PostStreamState from '../states/PostStreamState';
import Discussion from '../../common/models/Discussion';
import Post from '../../common/models/Post';
import { ApiResponseSingle } from '../../common/Store';
import PageStructure from './PageStructure';
import Placeholder from '../../common/components/Placeholder';
import RequestError from '../../common/utils/RequestError';

export interface IDiscussionPageAttrs extends IPageAttrs {
  id: string;
  near?: number;
}

/**
 * The `DiscussionPage` component displays a whole discussion page, including
 * the discussion list pane, the hero, the posts, and the sidebar.
 */
export default class DiscussionPage<CustomAttrs extends IDiscussionPageAttrs = IDiscussionPageAttrs> extends Page<CustomAttrs> {
  protected loading: boolean = true;

  protected PostStream: any = null;
  protected PostStreamScrubber: any = null;

  /**
   * The discussion that is being viewed.
   */
  protected discussion: Discussion | null = null;

  /**
   * What loading the discussion failed with, if it failed. The page shows it
   * in place of the discussion.
   */
  protected loadError: unknown = null;

  /**
   * A public API for interacting with the post stream.
   */
  protected stream: PostStreamState | null = null;

  /**
   * The number of the first post that is currently visible in the viewport.
   */
  protected near: number = 0;

  /**
   * The window of posts obtained without the post stream having to request
   * one — prefetched in parallel with the discussion, or embedded in the
   * server-preloaded document — pending consumption by show(). Stashed on the
   * instance rather than only threaded through show()'s arguments, so an
   * extension override of show() that forwards just the discussion (a common
   * mistake) cannot silently drop the window and force a redundant request.
   */
  protected pendingPostWindow: Post[] = [];

  /**
   * Whether saving the read position again would read notifications about posts
   * that were read before.
   */
  protected hasUnreadPostNotifications: boolean = false;

  protected useBrowserScrollRestoration = true;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.load();

    // A discussion opened directly has no list yet: only the index page fills
    // it. A reader who pinned the pane expects it here too, so load the
    // index's default list for them, on screens wide enough to pin the pane,
    // so nobody else pays for the request. Only a list that was never asked
    // for (its params are still the constructor's) is loaded: one the reader
    // was browsing stays theirs, even when it is empty, and a load that came
    // back empty or failed is not repeated on every discussion opened after it.
    //
    // The params are the index's, so that going to the default index reuses
    // the list, but without the sort, search and filter of this discussion's
    // URL, which are not the index's. This must stay after `this.load()`,
    // which takes the server's preloaded discussion: the list would otherwise
    // be handed that document as its own results.
    const list = app.discussions;

    if (!list.hasItems() && !list.isLoading() && Object.keys(list.getParams()).length === 0 && app.pane?.pinned && app.screen() === 'desktop-hd') {
      // A list that came back empty or failed leaves nothing to show, and the
      // pinned pane would otherwise keep its width as a blank gutter.
      const settled = () => {
        if (!list.hasItems() && !list.isLoading()) app.pane?.disable();
      };

      list.refreshParams({ ...app.search.state.params(), sort: undefined, q: undefined, filter: {} }, 1).then(settled, settled);
    }

    // If the discussion list has been loaded, then we'll enable the pane (and
    // hide it by default). Also, if we've just come from another discussion
    // page, then we don't want Mithril to redraw the whole page – if it did,
    // then the pane would redraw which would be slow and would cause problems with
    // event handlers.
    // We will also enable the pane if the discussion list is empty but loading,
    // because the DiscussionComposer refreshes the list and redirects to the new discussion at the same time.
    if (app.discussions.hasItems() || app.discussions.isLoading()) {
      app.pane?.enable();
      app.pane?.hide();
    }

    this.bodyClass = 'App--discussion';
  }

  onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onremove(vnode);

    // If we are indeed navigating away from this discussion, then disable the
    // discussion list pane. Also, if we're composing a reply to this
    // discussion, minimize the composer – unless it's empty, in which case
    // we'll just close it.
    app.pane?.disable();

    if (this.discussion && app.composer.composingReplyTo(this.discussion) && !app.composer?.fields?.content()) {
      app.composer.hide();
    } else {
      app.composer.minimize();
    }
  }

  view() {
    if (this.loadError) {
      // The error alert is dismissed by the next request, so the page keeps
      // its own copy of the message.
      const message =
        (this.loadError instanceof RequestError && this.loadError.alert?.content) || app.translator.trans('core.lib.error.generic_message');

      return (
        <PageStructure className="DiscussionPage" pane={() => <DiscussionListPane state={app.discussions} />}>
          <Placeholder text={message} />
        </PageStructure>
      );
    }

    // Keep the page shell rendered while the discussion loads. Bailing out to
    // a bare loading indicator here blanks the whole layout on every
    // discussion-to-discussion navigation — including the pinned discussion
    // list pane, whose contents are already cached and need no network.
    // PageStructure renders the spinner inside the main area and skips the
    // hero/sidebar/content closures while `loading` is set, so none of them
    // run without a discussion.
    const loading = this.loading || !this.discussion;

    return (
      <PageStructure
        className="DiscussionPage"
        loading={loading}
        hero={this.hero.bind(this)}
        sidebar={this.sidebar.bind(this)}
        pane={() => <DiscussionListPane state={app.discussions} />}
      >
        {loading || (
          <div className="DiscussionPage-stream">
            <this.PostStream discussion={this.discussion} stream={this.stream} onPositionChange={this.positionChanged.bind(this)} />
          </div>
        )}
      </PageStructure>
    );
  }

  /**
   * Function that renders the `sidebarItems` ItemList.
   */
  sidebar(): Mithril.Children {
    return (
      <nav className="DiscussionPage-nav">
        <ul>{listItems(this.sidebarItems().toArray())}</ul>
      </nav>
    );
  }

  /**
   * Renders the discussion's hero.
   */
  hero(): Mithril.Children {
    return <DiscussionHero discussion={this.discussion} />;
  }

  /**
   * Load the discussion from the API or use the preloaded one.
   */
  load(): void {
    // Once the visitor has left, `show()` must not run, nor what extensions add to
    // it: it would change the page they went to.
    const page = app.current;
    const preloadedDiscussion = app.preloadedApiDocument<Discussion>();

    // Kick off the network requests immediately: they must not wait for the
    // async component chunks below, and they must not wait for each other.
    // The post window is derivable from the route alone, so requesting it
    // serially after the discussion (what PostStreamState would do) wastes a
    // full round-trip on every discussion visited.
    let discussionPromise: Promise<ApiResponseSingle<Discussion>> | null = null;
    let postsPromise: Promise<Post[]> | null = null;

    if (!preloadedDiscussion) {
      discussionPromise = app.store
        .find<Discussion>('discussions', encodeURIComponent(m.route.param('id')), this.requestParams())
        .then((discussion) => {
          this.markIncludedPosts(discussion);

          return discussion;
        });
      postsPromise = this.prefetchPosts();
    }

    const components = Promise.all([import('./PostStream'), import('./PostStreamScrubber')]).then(([PostStreamImport, PostStreamScrubberImport]) => {
      this.PostStream = PostStreamImport.default;
      this.PostStreamScrubber = PostStreamScrubberImport.default;
    });

    if (preloadedDiscussion) {
      // Read the document before anything else (such as a live event) can push
      // the discussion again, which replaces its payload.
      const pagePostIds = preloadedDiscussion.payload.meta?.pagePostIds;
      this.markIncludedPosts(preloadedDiscussion);

      components.then(() => {
        // We must wrap this in a setTimeout because if we are mounting this
        // component for the first time on page load, then any calls to m.redraw
        // will be ineffective and thus any configs (scroll code) will be run
        // before stuff is drawn to the page.
        setTimeout(() => {
          if (app.current !== page) return;

          this.pendingPostWindow = this.preloadedNearPage(preloadedDiscussion, pagePostIds);
          this.show(preloadedDiscussion, this.pendingPostWindow);
        }, 0);
      });
    } else {
      // Handle a failure from here rather than once the components have loaded:
      // the request can fail first, and would then be an unhandled rejection.
      // The default error handler has already shown an alert by then.
      Promise.all([discussionPromise!, postsPromise ?? [], components]).then(
        ([discussion, posts]) => {
          if (app.current !== page) return;

          this.pendingPostWindow = posts;
          this.show(discussion, posts);
        },
        (error) => {
          this.loading = false;
          this.loadError = error;
          m.redraw();
        }
      );
    }

    m.redraw();
  }

  /**
   * Fetch the near-window of posts in parallel with the discussion request.
   *
   * This mirrors the request PostStreamState.loadNearNumber() would make
   * serially after the discussion arrives; with the window already loaded,
   * the stream finds its target post and makes no request of its own. Only
   * possible when the discussion is already in the store (in-app navigation —
   * exactly the case users notice), because the posts filter needs the ID and
   * the route only carries a slug. Returns null to keep the serial flow when
   * the discussion is unknown or the target is the reply placeholder. Failures
   * are swallowed: the discussion request owns error handling, and the stream
   * falls back to loading its own window.
   */
  protected prefetchPosts(): Promise<Post[]> | null {
    const idParam = m.route.param('id');
    const discussion = app.store.all<Discussion>('discussions').find((d) => d.slug() === idParam || d.id() === idParam);

    if (!discussion) return null;

    const nearParam = m.route.param('near');
    if (nearParam === 'reply') return null;

    const near = parseInt(nearParam);

    return app.store
      .find<Post[]>(
        'posts',
        {
          filter: { discussion: discussion.id() as string },
          page: { near: !isNaN(near) ? near : 1 },
        },
        undefined,
        { errorHandler: () => {} }
      )
      .catch(() => []);
  }

  /**
   * Get the parameters that should be passed in the API request to get the
   * discussion.
   */
  requestParams(): Record<string, unknown> {
    return {
      bySlug: true,
      page: { near: this.near },
    };
  }

  /**
   * Initialize the component to display the given discussion.
   */
  show(discussion: ApiResponseSingle<Discussion>, preloadedPosts: Post[] = []): void {
    // The visitor can leave while the stream loads its posts.
    const page = app.current;

    this.loading = false;

    // Recover the stashed window if an extension override of show() didn't
    // forward the posts argument — without it the stream would immediately
    // re-request posts we already have.
    if (!preloadedPosts.length && this.pendingPostWindow.length) {
      preloadedPosts = this.pendingPostWindow;
    }
    this.pendingPostWindow = [];

    app.history.push('discussion', discussion.title());
    app.setTitle(discussion.title());
    app.setTitleCount(0);

    // Set up the post stream for this discussion, along with the first page of
    // posts we want to display. Tell the stream to scroll down and highlight
    // the specific post that was routed to.
    this.stream = new PostStreamState(discussion, preloadedPosts);
    const rawNearParam = m.route.param('near');
    const nearParam = rawNearParam === 'reply' ? 'reply' : parseInt(rawNearParam);
    // Post numbers start at 1; use the first preloaded post (or 1) when near is
    // missing/invalid so the first post gets the pop-in.
    const targetPost = nearParam === 'reply' ? 'reply' : nearParam && !isNaN(nearParam) ? nearParam : (preloadedPosts[0]?.number() ?? 1);
    this.stream.goToNumber(targetPost, true).then(() => {
      this.discussion = discussion;

      page.set('discussion', discussion);
      page.set('stream', this.stream);

      m.redraw();
    });
  }

  /**
   * Extract the page of posts that was embedded in the server-preloaded
   * discussion document, so the post stream can render without re-fetching
   * the same posts via the API.
   *
   * On the initial page load, Content\Discussion embeds the requested page of
   * posts in the preloaded document (for a post link, the page that contains
   * the post; it needs them for the noscript content anyway), and `preloadedApiDocument()` has already pushed them into
   * the store by the time this runs. `pagePostIds` (the document's) tell that page
   * from posts that other relationships included, which can be next to it or
   * a longer run. Returns the page's longest run of posts that is contiguous in
   * stream order, as a gap would corrupt the visible window (#4137).
   */
  preloadedNearPage(discussion: ApiResponseSingle<Discussion>, pagePostIds?: string[]): Post[] {
    let best: Post[] = [];
    let current: Post[] = [];

    for (const id of discussion.postIds()) {
      const post = id && (!pagePostIds || pagePostIds.includes(id)) ? app.store.getById<Post>('posts', id) : null;

      if (post) {
        current.push(post);
        if (current.length > best.length) best = current;
      } else {
        current = [];
      }
    }

    return best;
  }

  /**
   * Tell the stream which of the document's posts aren't from its page of posts.
   */
  protected markIncludedPosts(discussion: ApiResponseSingle<Discussion>): void {
    const { included = [], meta } = discussion.payload ?? {};
    this.hasUnreadPostNotifications = !!meta?.hasUnreadPostNotifications;
    const pagePostIds: string[] = meta?.pagePostIds ?? [];

    PostStreamState.markIncluded(
      included
        .filter(({ type, id }) => type === 'posts' && !pagePostIds.includes(id))
        .map(({ id }) => app.store.getById<Post>('posts', id))
        .filter((post): post is Post => !!post)
    );
  }

  /**
   * Build an item list for the contents of the sidebar.
   */
  sidebarItems() {
    const items = new ItemList<Mithril.Children>();

    if (this.discussion) {
      items.add(
        'controls',
        <SplitDropdown
          icon="fas fa-ellipsis-v"
          className="App-primaryControl"
          buttonClassName="Button--primary"
          accessibleToggleLabel={app.translator.trans('core.forum.discussion_controls.toggle_dropdown_accessible_label')}
        >
          {DiscussionControls.controls(this.discussion, this).toArray()}
        </SplitDropdown>,
        100
      );
    }

    items.add('scrubber', <this.PostStreamScrubber stream={this.stream} className="App-titleControl" />, -100);

    return items;
  }

  /**
   * When the posts that are visible in the post stream change (i.e. the user
   * scrolls up or down), then we update the URL and mark the posts as read.
   *
   * URL and history writes are skipped when startNumber hasn't changed from the
   * last known position — this prevents double history churn from the immediate
   * post-scroll emit and the subsequent settle-end reconciliation both resolving
   * to the same post. Read-state saves are intentionally independent of this
   * guard and use their own endNumber condition.
   */
  positionChanged(startNumber: number, endNumber: number): void {
    const discussion = this.discussion;

    if (!discussion) return;

    // Only write history when the visible start post actually changed.
    if (startNumber !== this.near) {
      // Construct a URL to this discussion with the updated position, then
      // replace it into the window's history and our own history stack.
      const url = app.route.discussion(discussion, startNumber);
      this.near = startNumber;

      window.history.replaceState(null, document.title, url);
      app.history.push('discussion', discussion.title());
    }

    // If the user hasn't read past here before, then we'll update their read
    // state and redraw.
    const lastRead = discussion.lastReadPostNumber() || 0;
    const hasReadFurther = endNumber > lastRead;

    const hasNotifications = this.hasUnreadPostNotifications;

    if (app.session.user && (hasReadFurther || hasNotifications)) {
      this.hasUnreadPostNotifications = false;

      // A failed save has shown its own error and put the old read position
      // back, so the next scroll past here saves it again.
      saveReadPosition(discussion, hasReadFurther ? endNumber : lastRead).catch(() => {
        this.hasUnreadPostNotifications = hasNotifications;
      });
      m.redraw();
    }
  }
}
