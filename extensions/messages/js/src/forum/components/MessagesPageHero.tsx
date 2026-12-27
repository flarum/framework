import app from 'flarum/forum/app';
import Hero, { IHeroAttrs } from 'flarum/forum/components/Hero';
import Icon from 'flarum/common/components/Icon';
import ItemList from 'flarum/common/utils/ItemList';
import Avatar from 'flarum/common/components/Avatar';
import Tooltip from 'flarum/common/components/Tooltip';
import Badge from 'flarum/common/components/Badge';
import GroupBadge from 'flarum/common/components/GroupBadge';
import Link from 'flarum/common/components/Link';
import Button from 'flarum/common/components/Button';
import Dropdown from 'flarum/common/components/Dropdown';
import listItems from 'flarum/common/helpers/listItems';
import username from 'flarum/common/helpers/username';
import classList from 'flarum/common/utils/classList';
import type Group from 'flarum/common/models/Group';
import type Dialog from '../../common/models/Dialog';
import DetailsModal from './DetailsModal';
import RenameDialogModal from './RenameDialogModal';
import leaveDialog from '../utils/leaveDialog';
import chooseMembersToAdd from '../utils/chooseMembersToAdd';

import type Mithril from 'mithril';

export interface IMessagesPageHeroAttrs extends IHeroAttrs {
  /** The open conversation, which the hero then heads in place of the page. */
  dialog?: Dialog | null;
  /** The conversation the address names is still loading: its band is kept for it, empty. */
  loading?: boolean;
  /** After its members or title changed, for the notice of it to be brought into the stream. */
  onchange?: () => void;
  onleave?: () => void;
}

export default class MessagesPageHero<CustomAttrs extends IMessagesPageHeroAttrs = IMessagesPageHeroAttrs> extends Hero<CustomAttrs> {
  /** How many of a group's groups and members are shown before counting the rest. */
  static AVATARS = 3;

  className(): string {
    return classList('MessagesPageHero', {
      'MessagesPageHero--dialog': this.attrs.dialog || this.attrs.loading,
      'MessagesPageHero--group': this.attrs.dialog?.isGroup(),
    });
  }

  bodyItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (this.attrs.dialog) {
      items.add(
        'dialog',
        <div className="MessagesPageHero-dialog">
          {this.avatar()}
          <div className="MessagesPageHero-info">{this.info()}</div>
          <div className="MessagesPageHero-actions">{this.actionItems().toArray()}</div>
        </div>,
        80
      );
    } else if (this.attrs.loading) {
      items.add('dialog', <div className="MessagesPageHero-dialog" aria-busy="true" />, 80);
    } else {
      items.add('content', <div className="containerNarrow">{this.contentItems().toArray()}</div>, 80);
    }

    return items;
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'title',
      <h1 className="Hero-title">
        <Icon name="fas fa-envelope" /> {app.translator.trans('flarum-messages.forum.messages_page.hero.title')}
      </h1>,
      100
    );

    items.add('subtitle', <div className="Hero-subtitle">{app.translator.trans('flarum-messages.forum.messages_page.hero.subtitle')}</div>, 90);

    return items;
  }

  /**
   * The other member's avatar; in a group, the groups it is addressed to and
   * then the other members, as overlapping tiles of one size, the first few
   * shown and the rest counted.
   */
  avatar(): Mithril.Children {
    const dialog = this.attrs.dialog!;

    if (dialog.isGroup()) {
      const groups = (dialog.groups() || []).filter((group): group is Group => !!group);
      const users = dialog.recipients();
      const shown = MessagesPageHero.AVATARS;
      const hidden = groups.length + users.length - shown;

      // Tooltips go in `body`: a theme's header stacked over the hero would cover them.
      return (
        <div className="MessagesPageHero-avatars">
          {groups.slice(0, shown).map((group) => (
            <Tooltip text={group.namePlural()} container="body">
              <GroupBadge group={group} label="" role="img" className="MessagesPageHero-group" />
            </Tooltip>
          ))}
          {users.slice(0, Math.max(shown - groups.length, 0)).map((user) => (
            <Tooltip text={user.displayName()} container="body">
              <Avatar user={user} />
            </Tooltip>
          ))}
          {hidden > 0 && <span className="MessagesPageHero-more">+{hidden}</span>}
        </div>
      );
    }

    return <Avatar user={dialog.recipient()} />;
  }

  /**
   * Who the conversation is with: the other member, with their badges, or a
   * group's title and how many are in it, which opens the list of them.
   */
  info(): Mithril.Children {
    const dialog = this.attrs.dialog!;

    if (dialog.isGroup()) {
      return [
        <h1 className="MessagesPageHero-title">{dialog.title()}</h1>,
        <Button
          className="Button Button--link MessagesPageHero-members"
          onclick={() => app.modal.show(DetailsModal, { dialog, onchange: () => this.attrs.onchange?.() })}
        >
          {(dialog.groups() || []).length
            ? app.translator.trans('flarum-messages.forum.dialog_section.details_modal.recipients')
            : app.translator.trans('flarum-messages.forum.dialog_section.members_button', { count: (dialog.users() || []).length })}
        </Button>,
      ];
    }

    const recipient = dialog.recipient();
    const badges = recipient?.badges().toArray() || [];

    // A theme's header stacked over the hero would cover the badges' tooltips.
    // The attrs are copied: an extension's badge may share its attrs object.
    badges.forEach((badge: any) => {
      if (badge?.tag === Badge || badge?.tag?.prototype instanceof Badge) badge.attrs = { ...badge.attrs, tooltipContainer: 'body' };
    });

    return [
      <div className="MessagesPageHero-name">
        <h1 className="MessagesPageHero-title">
          {(recipient && <Link href={app.route.user(recipient!)}>{username(recipient)}</Link>) || username(recipient)}
        </h1>
        {!!badges.length && <ul className="MessagesPageHero-badges badges">{listItems(badges)}</ul>}
      </div>,
      this.recipientCannotReply() && (
        <div className="MessagesPageHero-cannotReply">{app.translator.trans('flarum-messages.forum.dialog_section.cannot_reply_text')}</div>
      ),
    ];
  }

  /**
   * Whether to say the other member can't reply: they can't send messages, and
   * the viewer can't send here either. Not to viewers who can't send at all,
   * who aren't told whether anyone else can. Never in a group, where the
   * others still can.
   */
  recipientCannotReply(): boolean {
    if (this.attrs.dialog!.isGroup()) return false;

    const recipient = this.attrs.dialog!.recipient();

    return !recipient || (app.session.user!.canSendAnyMessage() && !recipient.canSendAnyMessage() && !this.attrs.dialog!.canSendMessage());
  }

  actionItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'controls',
      <Dropdown
        icon="fas fa-ellipsis-h"
        className="MessagesPageHero-controls"
        buttonClassName="Button Button--icon Button--flat"
        menuClassName="Dropdown-menu--right"
        accessibleToggleLabel={app.translator.trans('flarum-messages.forum.dialog_section.controls_toggle_label')}
        label={app.translator.trans('flarum-messages.forum.dialog_section.controls_toggle_label')}
      >
        {this.controlItems().toArray()}
      </Dropdown>
    );

    return items;
  }

  controlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const dialog = this.attrs.dialog!;

    items.add(
      'details',
      <Button icon="fas fa-info-circle" onclick={() => app.modal.show(DetailsModal, { dialog, onchange: () => this.attrs.onchange?.() })}>
        {app.translator.trans('flarum-messages.forum.dialog_section.controls.details_button')}
      </Button>
    );

    if (dialog.canRename()) {
      items.add(
        'rename',
        // The group is told who named it: the notice is brought in afterwards.
        <Button icon="fas fa-pencil-alt" onclick={() => app.modal.show(RenameDialogModal, { dialog, onsave: () => this.attrs.onchange?.() })}>
          {app.translator.trans('flarum-messages.forum.dialog_section.controls.rename_button')}
        </Button>,
        50
      );
    }

    if (dialog.canAddMembers()) {
      items.add(
        'addMembers',
        <Button icon="fas fa-user-plus" onclick={() => chooseMembersToAdd(dialog, () => this.attrs.onchange?.())}>
          {app.translator.trans('flarum-messages.forum.dialog_section.controls.add_members_button')}
        </Button>,
        40
      );
    }

    if (dialog.isGroup()) {
      items.add(
        'leave',
        <Button icon="fas fa-sign-out-alt" onclick={() => this.leave()}>
          {app.translator.trans('flarum-messages.forum.dialog_section.controls.leave_button')}
        </Button>,
        -100
      );
    }

    return items;
  }

  /** Leaves the group, once the member has confirmed, and closes it. */
  async leave(): Promise<void> {
    // The hero may head something else by the time they answer.
    const dialog = this.attrs.dialog!;
    const confirmed = await app.confirm({
      title: app.translator.trans('flarum-messages.forum.dialog_section.leave_confirmation_title'),
      message: app.translator.trans('flarum-messages.forum.dialog_section.leave_confirmation'),
      confirmText: app.translator.trans('flarum-messages.forum.dialog_section.leave_confirm_button'),
      danger: true,
    });

    if (!confirmed) return;

    // A refusal is shown by the request itself.
    return leaveDialog(dialog).then(
      () => (this.attrs.onleave ? this.attrs.onleave() : m.route.set(app.route('messages'))),
      () => {}
    );
  }
}
