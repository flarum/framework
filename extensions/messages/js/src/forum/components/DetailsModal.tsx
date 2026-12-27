import app from 'flarum/forum/app';
import Modal, { type IInternalModalAttrs } from 'flarum/common/components/Modal';
import type Dialog from '../../common/models/Dialog';
import type User from 'flarum/common/models/User';
import Group from 'flarum/common/models/Group';
import ItemList from 'flarum/common/utils/ItemList';
import Mithril from 'mithril';
import Avatar from 'flarum/common/components/Avatar';
import Button from 'flarum/common/components/Button';
import GroupBadge from 'flarum/common/components/GroupBadge';
import fullTime from 'flarum/common/helpers/fullTime';
import username from 'flarum/common/helpers/username';
import Link from 'flarum/common/components/Link';
import listItems from 'flarum/common/helpers/listItems';
import extractText from 'flarum/common/utils/extractText';
import changeMembers from '../utils/changeMembers';
import chooseMembersToAdd from '../utils/chooseMembersToAdd';

export interface IDetailsModalAttrs extends IInternalModalAttrs {
  dialog: Dialog;
  onchange?: () => void;
}

export default class DetailsModal<CustomAttrs extends IDetailsModalAttrs = IDetailsModalAttrs> extends Modal<CustomAttrs> {
  className() {
    return 'Modal--small Modal--flat DetailsModal';
  }

  title() {
    return app.translator.trans('flarum-messages.forum.dialog_section.details_modal.title');
  }

  content() {
    const dialog = this.attrs.dialog;
    let recipients = (dialog.users() || []).filter(Boolean) as User[];

    return (
      <div className="Modal-body DetailsModal-infoGroups">
        <div className="DetailsModal-recipients DetailsModal-info">
          <div className="DetailsModal-info-title">{app.translator.trans('flarum-messages.forum.dialog_section.details_modal.recipients')}</div>
          <div className="DetailsModal-recipients-list">
            {(dialog.groups() || []).filter(Boolean).map(
              (group) =>
                group && (
                  <div className="DetailsModal-recipient" key={'group-' + group.id()}>
                    <GroupBadge group={group} className="DetailsModal-recipient-group" /> {group.namePlural()}
                    {dialog.canRemoveMembers() &&
                      (group.id() !== Group.ADMINISTRATOR_ID || dialog.canRemoveAdministrators()) &&
                      this.removeButton(group.namePlural(), [], [group])}
                  </div>
                )
            )}
            {recipients?.map((recipient: User) => {
              return (
                <div className="DetailsModal-recipient" key={'user-' + recipient.id()}>
                  <Avatar user={recipient} />
                  <Link href={app.route('user', { username: recipient.slug() })}>
                    <span className="DetailsModal-recipient-username">{username(recipient)}</span>
                  </Link>
                  <div className="badges">{listItems(recipient.badges().toArray())}</div>
                  {this.canRemove(recipient) && this.removeButton(extractText(username(recipient)), [recipient], [])}
                </div>
              );
            })}
          </div>
          {dialog.canAddMembers() && (
            <Button
              className="Button Button--link DetailsModal-addMembers"
              icon="fas fa-user-plus"
              onclick={() => chooseMembersToAdd(dialog, this.attrs.onchange)}
            >
              {app.translator.trans('flarum-messages.forum.dialog_section.details_modal.add_members_button')}
            </Button>
          )}
        </div>
        {this.infoItems().toArray()}
      </div>
    );
  }

  canRemove(recipient: User): boolean {
    const dialog = this.attrs.dialog;
    const isAdministrator = (recipient.groups() || []).some((group) => group && group.id() === Group.ADMINISTRATOR_ID);

    return !!dialog.canRemoveMembers() && recipient !== app.session.user && (!isAdministrator || !!dialog.canRemoveAdministrators());
  }

  removeButton(name: string, users: User[], groups: Group[]): Mithril.Children {
    const label = app.translator.trans('flarum-messages.forum.dialog_section.details_modal.remove_button', { name }, true);

    return (
      <Button
        className="Button Button--icon Button--link DetailsModal-remove"
        icon="fas fa-times"
        aria-label={label}
        title={label}
        onclick={() => this.remove(name, users, groups)}
      />
    );
  }

  async remove(name: string, users: User[], groups: Group[]): Promise<void> {
    const confirmed = await app.confirm({
      title: app.translator.trans('flarum-messages.forum.dialog_section.details_modal.remove_confirmation_title', { name }),
      message: app.translator.trans('flarum-messages.forum.dialog_section.details_modal.remove_confirmation', { name }),
      confirmText: app.translator.trans('flarum-messages.forum.dialog_section.details_modal.remove_button', { name }),
      danger: true,
    });

    if (!confirmed) return;

    // A refusal is shown by the request itself.
    return changeMembers(this.attrs.dialog, 'remove', users, groups).then(
      () => {
        this.attrs.onchange?.();
        m.redraw();
      },
      () => {}
    );
  }

  infoItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'created',
      <div className="DetailsModal-createdAt DetailsModal-info">
        <div className="DetailsModal-info-title">{app.translator.trans('flarum-messages.forum.dialog_section.details_modal.created_at')}</div>
        <div className="DetailsModal-info-content">{fullTime(this.attrs.dialog.createdAt())}</div>
      </div>
    );

    return items;
  }
}
