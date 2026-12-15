import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import HeaderSecondary from 'flarum/forum/components/HeaderSecondary';
import type ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import FlagsDropdown from 'ext:flarum/flags/forum/components/FlagsDropdown';
import MessageFlagList from './components/MessageFlagList';
import MessageFlagListState from './states/MessageFlagListState';

const canViewMessageFlags = () => !!app.forum.attribute<boolean>('canViewMessageFlags');

export default function addMessageFlags() {
  app.messageFlags = new MessageFlagListState();

  // For those who may read reported messages but not flagged posts.
  extend(HeaderSecondary.prototype, 'items', function (items: ItemList<Mithril.Children>) {
    if (canViewMessageFlags() && !items.has('flags')) {
      items.add('flags', <FlagsDropdown state={app.flags} />, 15);
    }
  });

  extend('ext:flarum/flags/forum/components/FlagList', 'view', function (vdom: Mithril.Vnode<any>) {
    if (!canViewMessageFlags()) return;

    const state = app.messageFlags;

    if (!app.forum.attribute<boolean>('canViewFlags')) {
      vdom.attrs.title = app.translator.trans('flarum-messages.forum.message_flags.title');
      vdom.attrs.emptyText = app.translator.trans('flarum-messages.forum.message_flags.empty_text');
      vdom.attrs.loading = state.isInitialLoading();
      vdom.attrs.hasItems = state.hasItems();
    } else {
      vdom.attrs.loading = vdom.attrs.loading || state.isInitialLoading();
      vdom.attrs.hasItems = vdom.attrs.hasItems || state.hasItems();
    }

    (vdom.children as Mithril.ChildArray).push(<MessageFlagList state={state} />);
  });

  // In the drawer the tap opens the flags page, which loads the list itself.
  // Read the drawer before the original runs, as it closes the drawer.
  override(FlagsDropdown.prototype, 'onclick', function (original: (...args: unknown[]) => void, ...args: unknown[]) {
    const inDrawer = app.drawer.isOpen();

    original(...args);

    if (canViewMessageFlags() && !inDrawer) app.messageFlags.load().catch(() => {});
  });

  extend('ext:flarum/flags/forum/components/FlagsPage', 'oninit', function () {
    if (canViewMessageFlags()) app.messageFlags.load().catch(() => {});
  });

  override(FlagsDropdown.prototype, 'getUnreadCount', function (original: () => number) {
    return (original() || 0) + (app.forum.attribute<number>('messageFlagCount') || 0);
  });

  override(FlagsDropdown.prototype, 'getNewCount', function (original: () => number) {
    return (original() || 0) + (app.session.user?.attribute<number>('newMessageFlagCount') || 0);
  });
}
