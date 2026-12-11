import app from '../../forum/app';
import Component, { ComponentAttrs } from '../../common/Component';
import Link from '../../common/components/Link';
import highlight from '../../common/helpers/highlight';
import classList from '../../common/utils/classList';
import abbreviateNumber from '../../common/utils/abbreviateNumber';
import extractText from '../../common/utils/extractText';
import ItemList from '../../common/utils/ItemList';
import Dropdown from '../../common/components/Dropdown';
import Icon from '../../common/components/Icon';
import DiscussionControls from '../utils/DiscussionControls';
import MinimalDiscussionListItem, { IDiscussionListItemAttrs } from './MinimalDiscussionListItem';
import type Mithril from 'mithril';
import type User from '../../common/models/User';
import humanTime from '../../common/utils/humanTime';

export type { IDiscussionListItemAttrs } from './MinimalDiscussionListItem';

/**
 * The `DiscussionListItem` component shows a single discussion in the
 * discussion list.
 */
export default class DiscussionListItem<
  CustomAttrs extends IDiscussionListItemAttrs = IDiscussionListItemAttrs,
> extends MinimalDiscussionListItem<CustomAttrs> {
  protected modifierClassName(): string | null {
    return null;
  }

  viewItems(): ItemList<Mithril.Children> {
    const items = super.viewItems();

    items.add('slidableUnderneath', this.slidableUnderneathView(), 90);

    const controls = DiscussionControls.controls(this.attrs.discussion, this).toArray();

    if (controls.length) {
      items.add('controls', this.controlsView(controls), 70);
    }

    return items;
  }

  controlsView(controls: Mithril.ChildArray): Mithril.Children {
    return (
      <Dropdown
        icon="fas fa-ellipsis-v"
        className="DiscussionListItem-controls"
        buttonClassName="Button Button--icon Button--flat Slidable-underneath Slidable-underneath--right"
        accessibleToggleLabel={app.translator.trans('core.forum.discussion_controls.toggle_dropdown_accessible_label')}
      >
        {controls}
      </Dropdown>
    );
  }

  slidableUnderneathView(): Mithril.Children {
    const discussion = this.attrs.discussion;
    const isUnread = discussion.isUnread();

    return (
      <span
        className={classList('Slidable-underneath Slidable-underneath--left Slidable-underneath--elastic', { disabled: !isUnread })}
        onclick={this.markAsRead.bind(this)}
      >
        <Icon name={'fas fa-check'} />
      </span>
    );
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = super.contentItems();
    items.add('stats', this.statsView(), 70);
    return items;
  }

  authorItems(): ItemList<Mithril.Children> {
    const items = super.authorItems();
    items.add('badges', this.badgesView(), 90);
    return items;
  }

  authorTooltipText(user: User | null | false): Mithril.Children {
    return app.translator.trans('core.forum.discussion_list.started_text', {
      user,
      ago: humanTime(this.attrs.discussion.createdAt()),
    });
  }

  mainView(): Mithril.Children {
    const discussion = this.attrs.discussion;
    const jumpTo = this.getJumpTo();

    return (
      <Link href={app.route.discussion(discussion, jumpTo)} className="DiscussionListItem-main">
        <h2 className="DiscussionListItem-title">{highlight(discussion.title(), this.highlightRegExp)}</h2>
        <ul className="DiscussionListItem-info">{this.infoItems().toArray()}</ul>
      </Link>
    );
  }

  showRepliesCount() {
    return this.attrs.params.sort === 'top';
  }

  statsView(): Mithril.Children {
    return <div className="DiscussionListItem-stats">{this.statsItems().toArray()}</div>;
  }

  statsItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    items.add('replyCount', this.replyCountItem(), 70);
    return items;
  }

  replyCountItem() {
    const discussion = this.attrs.discussion;
    const showUnread = !this.showRepliesCount() && discussion.isUnread();
    const a11yKey = showUnread ? 'core.forum.discussion_list.unread_replies_a11y_label' : 'core.forum.discussion_list.total_replies_a11y_label';

    return (
      <DiscussionListItemStatsItem
        className="DiscussionListItem-count"
        icon={
          showUnread ? (
            // The solid comment against the read state's regular one signals
            // unread, so it must keep its weight under a forced style.
            [
              <Icon name={'fas fa-check _checkmark'} />,
              <Icon name={'fa-solid fa-comment _comment'} noStyleOverride />,
            ]
          ) : (
            <Icon name={'far fa-comment'} />
          )
        }
        label={showUnread ? abbreviateNumber(discussion.unreadCount()) : abbreviateNumber(discussion.replyCount())}
        a11yLabel={extractText(
          app.translator.trans(a11yKey, { count: showUnread ? discussion.unreadCount() : discussion.replyCount() })
        )}
        onclick={showUnread ? this.markAsRead.bind(this) : undefined}
      />
    );
  }
}

export interface DiscussionListItemStatsItemAttrs extends ComponentAttrs {
  icon: string;
  label: string;
  a11yLabel?: string;
}

export class DiscussionListItemStatsItem extends Component<DiscussionListItemStatsItemAttrs> {
  view(vnode: Mithril.Vnode<DiscussionListItemStatsItemAttrs>) {
    const { icon, label, a11yLabel, className, ...attrs } = vnode.attrs;
    const Tag = attrs.onclick ? 'button' : 'span';

    return (
      <Tag className={classList('DiscussionListItem-stats-item', className, { 'Button--ua-reset': Tag === 'button' })} {...attrs}>
        <span className="DiscussionListItem-stats-item-icon">{icon}</span>
        <span className="DiscussionListItem-stats-item-label">
          <span aria-hidden="true">{label}</span>
          <span className="visually-hidden">{a11yLabel ?? label}</span>
        </span>
      </Tag>
    );
  }
}
