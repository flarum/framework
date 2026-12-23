import app from '../../forum/app';
import Component from '../../common/Component';
import listItems from '../../common/helpers/listItems';
import Button from '../../common/components/Button';
import Link from '../../common/components/Link';
import Discussion from '../../common/models/Discussion';
import ItemList from '../../common/utils/ItemList';
import Tooltip from '../../common/components/Tooltip';
import LoadingIndicator from '../../common/components/LoadingIndicator';
import HeaderList from './HeaderList';
import HeaderListGroup from './HeaderListGroup';
import NotificationType from './NotificationType';

/**
 * The `NotificationList` component displays a list of the logged-in user's
 * notifications, grouped by discussion unless their type registers a group.
 */
export default class NotificationList extends Component {
  view() {
    const state = this.attrs.state;

    return (
      <HeaderList
        className="NotificationList"
        title={app.translator.trans('core.forum.notifications.title')}
        controls={this.controlItems()}
        hasItems={state.hasItems()}
        loading={state.isLoading() && !state.hasItems()}
        emptyText={app.translator.trans('core.forum.notifications.empty_text')}
        loadMore={() => state.hasNext() && !state.isLoadingNext() && state.loadNext()}
      >
        {this.content(state)}
      </HeaderList>
    );
  }

  controlItems() {
    const items = new ItemList();
    const state = this.attrs.state;

    items.add(
      'mark_all_as_read',
      <Tooltip text={app.translator.trans('core.forum.notifications.mark_all_as_read_tooltip')} container="body">
        <Button className="Button Button--link" icon="fas fa-check" onclick={state.markAllAsRead.bind(state)} />
      </Tooltip>,
      70
    );

    items.add(
      'delete_all',
      <Tooltip text={app.translator.trans('core.forum.notifications.delete_all_tooltip')} container="body">
        <Button
          className="Button Button--link"
          icon="fas fa-trash-alt"
          onclick={async () => {
            const confirmed = await app.confirm({
              title: app.translator.trans('core.forum.notifications.delete_all_confirm_title'),
              message: app.translator.trans('core.forum.notifications.delete_all_confirm'),
              confirmText: app.translator.trans('core.forum.notifications.delete_all_button'),
              danger: true,
            });

            if (confirmed) state.deleteAll.call(state);
          }}
        />
      </Tooltip>,
      50
    );

    return items;
  }

  content(state) {
    if (state.hasItems()) {
      const pages = state
        .getPages()
        .map((page) =>
          this.groups(page.items).map((group) => (
            <HeaderListGroup label={this.groupHeader(group)}>
              {group.notifications.map((notification) => <NotificationType notification={notification} />).filter((component) => !!component)}
            </HeaderListGroup>
          ))
        );

      // Keep the loaded pages on screen while the next one loads, so the reader
      // doesn't lose their place.
      return [pages, state.isLoadingNext() && <LoadingIndicator className="LoadingIndicator--block" />];
    }

    return null;
  }

  /**
   * Sort notifications into groups, in the order each group first appears.
   */
  groups(notifications) {
    const groups = new Map();

    notifications.forEach((notification) => {
      if (typeof notification.subject() === 'undefined') return;

      const group = this.groupFor(notification);

      if (!groups.has(group.key)) groups.set(group.key, { ...group, notifications: [] });

      groups.get(group.key).notifications.push(notification);
    });

    return Array.from(groups.values());
  }

  groupFor(notification) {
    const group = app.notificationGroups[notification.contentType()]?.(notification);

    // Prefixed so that an extension's key can't merge its group into a discussion's.
    if (group) return { ...group, key: `custom:${group.key}` };

    const subject = notification.subject();

    let discussion = null;
    if (subject instanceof Discussion) discussion = subject;
    else if (subject && subject.discussion) discussion = subject.discussion();

    return discussion ? { key: `discussion:${discussion.id()}`, discussion } : { key: 'neutral', label: app.forum.attribute('title') };
  }

  groupHeader(group) {
    const { discussion } = group;
    const label = discussion ? discussion.title() : group.label;
    const href = discussion ? app.route.discussion(discussion) : group.href;
    const badges = discussion ? discussion.badges().toArray() : group.badges;

    if (!href && !badges?.length) return label;

    const content = [badges && !!badges.length && <ul className="HeaderListGroup-badges badges">{listItems(badges)}</ul>, <span>{label}</span>];

    if (!href) return content;

    return (
      <Link href={href} external={href.includes('://') || undefined}>
        {content}
      </Link>
    );
  }
}
