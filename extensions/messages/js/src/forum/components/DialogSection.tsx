import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Dialog from '../../common/models/Dialog';
import type Mithril from 'mithril';
import MessageStream from './MessageStream';
import username from 'flarum/common/helpers/username';
import MessageStreamState from '../states/MessageStreamState';
import Avatar from 'flarum/common/components/Avatar';
import GroupBadge from 'flarum/common/components/GroupBadge';
import type Group from 'flarum/common/models/Group';
import Link from 'flarum/common/components/Link';
import app from 'flarum/forum/app';
import ItemList from 'flarum/common/utils/ItemList';
import Button from 'flarum/common/components/Button';
import Dropdown from 'flarum/common/components/Dropdown';
import DetailsModal from './DetailsModal';
import RenameDialogModal from './RenameDialogModal';
import listItems from 'flarum/common/helpers/listItems';
import classList from 'flarum/common/utils/classList';
import leaveDialog from '../utils/leaveDialog';
import chooseMembersToAdd from '../utils/chooseMembersToAdd';

export interface IDialogStreamAttrs extends ComponentAttrs {
  dialog: Dialog;
  onback?: () => void;
}

export default class DialogSection<CustomAttrs extends IDialogStreamAttrs = IDialogStreamAttrs> extends Component<CustomAttrs> {
  protected loading = false;
  protected messages!: MessageStreamState;
  /**
   * The permalinked message, taken from the route once. The stream drops it
   * from the address after opening on it, and the route's own copy would
   * still say it afterwards.
   */
  protected near: number | null = null;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.near = parseInt(m.route.param('near')) || null;
    this.messages = new MessageStreamState(this.requestParams());

    this.messages.refresh();
  }

  requestParams(): any {
    const params: any = {
      filter: {
        dialog: this.attrs.dialog.id(),
      },
      sort: '-number',
    };

    if (this.near) {
      params.page = { near: this.near };
    }

    return params;
  }

  view() {
    return (
      <div className={classList('DialogSection', { 'DialogSection--group': this.attrs.dialog.isGroup() })}>
        <div className="DialogSection-header">
          {this.headerAvatar()}
          <div className="DialogSection-header-info">{this.headerInfo()}</div>
          <div className="DialogSection-header-actions">{this.actionItems().toArray()}</div>
        </div>
        <MessageStream dialog={this.attrs.dialog} state={this.messages} near={this.near} />
      </div>
    );
  }

  /** How many of a group's groups and members the header shows before counting the rest. */
  static HEADER_AVATARS = 3;

  /**
   * The other member's avatar; in a group, the groups it is addressed to and
   * then the other members, as overlapping tiles of one size, the first few
   * shown and the rest counted.
   */
  headerAvatar(): Mithril.Children {
    const dialog = this.attrs.dialog;

    if (dialog.isGroup()) {
      const groups = (dialog.groups() || []).filter((group): group is Group => !!group);
      const users = dialog.recipients();
      const shown = DialogSection.HEADER_AVATARS;
      const hidden = groups.length + users.length - shown;

      return (
        <div className="DialogSection-header-avatars">
          {groups.slice(0, shown).map((group) => (
            <GroupBadge group={group} label={group.namePlural()} className="DialogSection-header-group" />
          ))}
          {users.slice(0, Math.max(shown - groups.length, 0)).map((user) => (
            <Avatar user={user} />
          ))}
          {hidden > 0 && <span className="DialogSection-header-more">+{hidden}</span>}
        </div>
      );
    }

    return <Avatar user={dialog.recipient()} />;
  }

  /**
   * Who the conversation is with: the other member, with their badges, or a
   * group's title and how many are in it, which opens the list of them.
   */
  headerInfo(): Mithril.Children {
    const dialog = this.attrs.dialog;

    if (dialog.isGroup()) {
      return [
        <h2 className="DialogSection-header-info-title">{dialog.title()}</h2>,
        <Button
          className="Button Button--link DialogSection-members"
          onclick={() => app.modal.show(DetailsModal, { dialog, onchange: () => this.membersChanged() })}
        >
          {(dialog.groups() || []).length
            ? app.translator.trans('flarum-messages.forum.dialog_section.details_modal.recipients')
            : app.translator.trans('flarum-messages.forum.dialog_section.members_button', { count: (dialog.users() || []).length })}
        </Button>,
      ];
    }

    const recipient = dialog.recipient();

    return [
      <h2 className="DialogSection-header-info-title">
        {(recipient && <Link href={app.route.user(recipient!)}>{username(recipient)}</Link>) || username(recipient)}
        {!this.recipientCannotReply() ? null : (
          <span className="DialogSection-header-info-helperText">
            {app.translator.trans('flarum-messages.forum.dialog_section.cannot_reply_text')}
          </span>
        )}
      </h2>,
      <div className="badges">{listItems(recipient?.badges().toArray() || [])}</div>,
    ];
  }

  /**
   * Whether to say the other member can't reply: they can't send messages, and
   * the viewer can't send here either. Not to viewers who can't send at all,
   * who aren't told whether anyone else can. Never in a group, where the
   * others still can.
   */
  recipientCannotReply(): boolean {
    if (this.attrs.dialog.isGroup()) return false;

    const recipient = this.attrs.dialog.recipient();

    return !recipient || (app.session.user!.canSendAnyMessage() && !recipient.canSendAnyMessage() && !this.attrs.dialog.canSendMessage());
  }

  actionItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'back',
      <Button className="Button Button--icon DialogSection-back" icon="fas fa-arrow-left" onclick={this.attrs.onback}>
        {app.translator.trans('flarum-messages.forum.dialog_section.back_label')}
      </Button>
    );

    items.add(
      'details',
      <Dropdown
        icon="fas fa-ellipsis-h"
        className="DialogSection-controls"
        buttonClassName="Button Button--icon"
        accessibleToggleLabel={app.translator.trans('flarum-messages.forum.dialog_section.controls_toggle_label')}
        label={app.translator.trans('flarum-messages.forum.dialog_section.controls_toggle_label')}
      >
        {this.controlItems().toArray()}
      </Dropdown>
    );

    return items;
  }

  controlItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'details',
      <Button
        icon="fas fa-info-circle"
        onclick={() => app.modal.show(DetailsModal, { dialog: this.attrs.dialog, onchange: () => this.membersChanged() })}
      >
        {app.translator.trans('flarum-messages.forum.dialog_section.controls.details_button')}
      </Button>
    );

    // Where the forum lets members name groups, and this one may.
    if (this.attrs.dialog.canRename()) {
      items.add(
        'rename',
        <Button
          icon="fas fa-pencil-alt"
          onclick={() =>
            app.modal.show(RenameDialogModal, {
              dialog: this.attrs.dialog,
              // The group is told who named it: bring that notice in.
              onsave: () => this.messages.catchUp().then(() => m.redraw()),
            })
          }
        >
          {app.translator.trans('flarum-messages.forum.dialog_section.controls.rename_button')}
        </Button>,
        50
      );
    }

    if (this.attrs.dialog.canAddMembers()) {
      items.add(
        'addMembers',
        <Button icon="fas fa-user-plus" onclick={() => chooseMembersToAdd(this.attrs.dialog, () => this.membersChanged())}>
          {app.translator.trans('flarum-messages.forum.dialog_section.controls.add_members_button')}
        </Button>,
        40
      );
    }

    // Only a group: leaving a direct conversation would leave nobody in it.
    if (this.attrs.dialog.isGroup()) {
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

  /** The notice of who was brought in or taken out, once the stream is at its end. */
  membersChanged(): void {
    this.messages.catchUp().then(() => m.redraw());
  }

  /** Leaves the group, once the member has confirmed, and closes it. */
  async leave(): Promise<void> {
    const confirmed = await app.confirm({
      message: app.translator.trans('flarum-messages.forum.dialog_section.leave_confirmation'),
      confirmText: app.translator.trans('flarum-messages.forum.dialog_section.controls.leave_button'),
      danger: true,
    });

    if (!confirmed) return;

    // A refusal is shown by the request itself.
    return leaveDialog(this.attrs.dialog).then(
      () => (this.attrs.onback ? this.attrs.onback() : m.route.set(app.route('messages'))),
      () => {}
    );
  }
}
