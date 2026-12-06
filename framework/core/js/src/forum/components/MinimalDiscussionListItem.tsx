import app from '../../forum/app';
import Component, { ComponentAttrs } from '../../common/Component';
import Link from '../../common/components/Link';
import listItems from '../../common/helpers/listItems';
import highlight from '../../common/helpers/highlight';
import humanTime from '../../common/utils/humanTime';
import ItemList from '../../common/utils/ItemList';
import Tooltip from '../../common/components/Tooltip';
import Avatar from '../../common/components/Avatar';
import classList from '../../common/utils/classList';
import DiscussionPage from './DiscussionPage';
import escapeRegExp from '../../common/utils/escapeRegExp';
import slidable from '../utils/slidable';
import SubtreeRetainer from '../../common/utils/SubtreeRetainer';
import TerminalPost from './TerminalPost';
import type Discussion from '../../common/models/Discussion';
import type Post from '../../common/models/Post';
import type User from '../../common/models/User';
import type Mithril from 'mithril';
import type { DiscussionListParams } from '../states/DiscussionListState';

export interface IDiscussionListItemAttrs extends ComponentAttrs {
  discussion: Discussion;
  post?: Post;
  params: DiscussionListParams;
  jumpTo?: number;
  author?: User;
  slidable?: boolean;
}

/**
 * The `MinimalDiscussionListItem` component shows a compact discussion result.
 * It is also the base for the full discussion list item.
 */
export default class MinimalDiscussionListItem<
  CustomAttrs extends IDiscussionListItemAttrs = IDiscussionListItemAttrs,
> extends Component<CustomAttrs> {
  subtree!: SubtreeRetainer;

  highlightRegExp?: RegExp;

  protected modifierClassName(): string | null {
    return 'MinimalDiscussionListItem';
  }

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.subtree = new SubtreeRetainer(
      () => this.attrs.discussion.freshness,
      () => {
        const time = app.session.user && app.session.user.markedAllAsReadAt();
        return time && time.getTime();
      },
      () => this.active()
    );
  }

  elementAttrs() {
    return {
      className: classList('DiscussionListItem', this.attrs.className, {
        active: this.active(),
        'DiscussionListItem--hidden': this.attrs.discussion.isHidden(),
        Slidable: this.isSlidableEnabled(),
      }, this.modifierClassName()),
    };
  }

  view() {
    const attrs = this.elementAttrs();

    return <div {...attrs}>{this.viewItems().toArray()}</div>;
  }

  viewItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    items.add('content', this.contentView(), 80);
    return items;
  }

  contentView(): Mithril.Children {
    const discussion = this.attrs.discussion;
    const isUnread = discussion.isUnread();
    const isRead = discussion.isRead();

    return (
      <div className={classList('DiscussionListItem-content', 'Slidable-content', { unread: isUnread, read: isRead })}>
        {this.contentItems().toArray()}
      </div>
    );
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    items.add('author', this.authorView(), 100);
    items.add('main', this.mainView(), 80);
    return items;
  }

  authorView(): Mithril.Children {
    return <div className="DiscussionListItem-author">{this.authorItems().toArray()}</div>;
  }

  authorItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const discussion = this.attrs.discussion;
    const user = this.attrs.author || discussion.user();

    items.add(
      'avatar',
      <Tooltip text={this.authorTooltipText(user)} position="right">
        {user ? (
          <Link className="DiscussionListItem-author-avatar" href={app.route.user(user)}>
            <Avatar user={user} title="" />
          </Link>
        ) : (
          <span className="DiscussionListItem-author-avatar">
            <Avatar user={null} title="" />
          </span>
        )}
      </Tooltip>,
      100
    );

    return items;
  }

  authorTooltipText(user: User | null | false): Mithril.Children {
    const post = this.attrs.post;

    if (!post) {
      return app.translator.trans('core.forum.discussion_list.started_text', {
        user,
        ago: humanTime(this.attrs.discussion.createdAt()),
      });
    }

    return app.translator.trans('core.forum.discussion_list.replied_text', {
      user,
      ago: humanTime(post.createdAt()),
    });
  }

  badgesView(): Mithril.Children {
    const discussion = this.attrs.discussion;

    return <ul className="DiscussionListItem-badges badges badges--packed">{listItems(discussion.badges().toArray())}</ul>;
  }

  mainView(): Mithril.Children {
    const discussion = this.attrs.discussion;
    const jumpTo = this.getJumpTo();

    return (
      <Link href={app.route.discussion(discussion, jumpTo)} className="DiscussionListItem-main">
        <h2 className="DiscussionListItem-title">
          {this.badgesView()}
          <div>{highlight(discussion.title(), this.highlightRegExp)}</div>
        </h2>
        <ul className="DiscussionListItem-info">{listItems(this.infoItems().toArray())}</ul>
      </Link>
    );
  }

  getJumpTo() {
    if (this.attrs.jumpTo) {
      return this.attrs.jumpTo;
    }

    const discussion = this.attrs.discussion;
    let jumpTo = 0;

    if (this.attrs.params.q) {
      const post = discussion.mostRelevantPost();
      if (post) {
        jumpTo = post.number();
      }

      const phrase = escapeRegExp(this.attrs.params.q);
      this.highlightRegExp = new RegExp(phrase + '|' + phrase.trim().replace(/\s+/g, '|'), 'gi');
    } else {
      jumpTo = Math.min(discussion.lastPostNumber() ?? 0, (discussion.lastReadPostNumber() || 0) + 1);
    }

    return jumpTo;
  }

  protected isSlidableEnabled(): boolean {
    if (this.attrs.slidable === false) {
      return false;
    }

    return 'ontouchstart' in window;
  }

  oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.oncreate(vnode);

    if (this.isSlidableEnabled()) {
      const slidableInstance = slidable(this.element);

      this.$('.DiscussionListItem-controls').on('hidden.bs.dropdown', () => slidableInstance.reset());
    }
  }

  onbeforeupdate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onbeforeupdate(vnode);

    return this.subtree.needsRebuild();
  }

  active() {
    return app.current.matches(DiscussionPage, { discussion: this.attrs.discussion });
  }

  showFirstPost() {
    return ['newest', 'oldest'].includes(this.attrs.params.sort ?? '');
  }

  markAsRead() {
    const discussion = this.attrs.discussion;

    if (discussion.isUnread()) {
      discussion.save({ lastReadPostNumber: discussion.lastPostNumber() });
      m.redraw();
    }
  }

  infoItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (this.attrs.params.q) {
      const post = this.attrs.post || this.attrs.discussion.mostRelevantPost() || this.attrs.discussion.firstPost();

      if (post && post.contentType() === 'comment') {
        const excerpt = highlight(post.contentPlain() ?? '', this.highlightRegExp, 175);
        items.add('excerpt', excerpt, -100);
      }
    } else {
      items.add('terminalPost', <TerminalPost discussion={this.attrs.discussion} lastPost={!this.showFirstPost()} />);
    }

    return items;
  }
}
