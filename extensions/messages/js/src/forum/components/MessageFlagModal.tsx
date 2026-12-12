import app from 'flarum/forum/app';
import Modal, { type IInternalModalAttrs } from 'flarum/common/components/Modal';
import Avatar from 'flarum/common/components/Avatar';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import username from 'flarum/common/helpers/username';
import humanTime from 'flarum/common/helpers/humanTime';
import classList from 'flarum/common/utils/classList';
import ItemList from 'flarum/common/utils/ItemList';
import UserControls from 'flarum/forum/utils/UserControls';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';
import type DialogMessageFlag from '../models/DialogMessageFlag';
import type { DialogMessageFlagCopy } from '../models/DialogMessageFlag';

export interface IMessageFlagModalAttrs extends IInternalModalAttrs {
  flag: DialogMessageFlag;
}

/** Shows the copies the reports hold: never the conversation, which only its members can open. */
export default class MessageFlagModal<CustomAttrs extends IMessageFlagModalAttrs = IMessageFlagModalAttrs> extends Modal<CustomAttrs> {
  protected flag: DialogMessageFlag | null = null;
  /** Whose copy is shown. */
  protected selected: DialogMessageFlag | null = null;
  protected dismissing = false;
  /** Closed already: a request settling now mustn't close whichever modal is open instead. */
  protected closed = false;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    app.store.find<DialogMessageFlag>('dialog-message-flags', this.attrs.flag.id()!).then(
      (flag) => {
        this.flag = flag;
        this.selected = this.mostShared(flag);
        m.redraw();
      },
      () => this.closed || this.hide()
    );
  }

  onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onremove(vnode);

    this.closed = true;
  }

  className() {
    return 'MessageFlagModal Modal--large';
  }

  title() {
    return app.translator.trans('flarum-messages.forum.message_flag_modal.title');
  }

  content() {
    const flag = this.flag;

    if (!flag) {
      return (
        <div className="Modal-body">
          <LoadingIndicator />
        </div>
      );
    }

    return [
      <div className="Modal-body">
        <p className="helpText">{app.translator.trans('flarum-messages.forum.message_flag_modal.privacy_text')}</p>
        <ul className="MessageFlagModal-reports">
          {this.reports().map((report) => (
            <li className={classList('MessageFlagModal-report', { active: report === this.selected })}>{this.reportItem(report)}</li>
          ))}
        </ul>
        <div className="MessageFlagModal-copy">{(this.selected?.messages() || []).map((message) => this.copyItem(message))}</div>
      </div>,
      <div className="Modal-footer">
        <div className="MessageFlagModal-actions">{this.actionItems(flag).toArray()}</div>
      </div>,
    ];
  }

  reports(): DialogMessageFlag[] {
    return (this.flag!.reports() || []).filter((report): report is DialogMessageFlag => !!report);
  }

  /** The copy with the most context, which tells the most. */
  protected mostShared(flag: DialogMessageFlag): DialogMessageFlag {
    return this.reports().reduce((most, report) => ((report.messages()?.length || 0) > (most.messages()?.length || 0) ? report : most), flag);
  }

  reportItem(report: DialogMessageFlag): Mithril.Children {
    const reason = report.reason();
    const shared = report.messages()?.length || 0;

    return [
      <div className="MessageFlagModal-reportText">
        {app.translator.trans(
          reason
            ? 'flarum-messages.forum.message_flag_modal.reported_by_with_reason_text'
            : 'flarum-messages.forum.message_flag_modal.reported_by_text',
          {
            user: report.user() || null,
            username: username(report.user() || null),
            reason: reason ? app.translator.trans(`flarum-flags.forum.flag_post.reason_${reason}_label`) : null,
            time: humanTime(report.createdAt()),
          }
        )}
      </div>,
      !!report.reasonDetail() && <div className="MessageFlagModal-reportDetail">{report.reasonDetail()}</div>,
      report !== this.selected && (
        <Button className="Button Button--link" onclick={() => (this.selected = report)}>
          {app.translator.trans('flarum-messages.forum.message_flag_modal.show_copy_button', { count: shared })}
        </Button>
      ),
    ];
  }

  copyItem(message: DialogMessageFlagCopy): Mithril.Children {
    const user = message.userId ? app.store.getById<User>('users', String(message.userId)) : null;

    return (
      <div className={classList('MessageFlagModal-message', { 'MessageFlagModal-message--reported': message.reported })}>
        <div className="MessageFlagModal-messageHeader">
          <Avatar user={user || null} />
          {user ? <Link href={app.route.user(user)}>{username(user)}</Link> : username(null)}
          <span className="MessageFlagModal-messageTime">{humanTime(new Date(message.createdAt))}</span>
          {!!message.editedAt && (
            <span className="MessageFlagModal-messageEdited">{app.translator.trans('flarum-messages.forum.message_flag_modal.edited_text')}</span>
          )}
          {message.reported && (
            <span className="MessageFlagModal-reportedLabel">{app.translator.trans('flarum-messages.forum.message_flag_modal.reported_label')}</span>
          )}
        </div>
        <div className="Post-body">{m.trust(message.contentHtml)}</div>
      </div>
    );
  }

  actionItems(flag: DialogMessageFlag): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const author = flag.author();

    if (author) {
      // Offered by flarum/suspend, only to those who may suspend this author.
      const controls = UserControls.moderationControls(author);

      if (controls.has('suspend')) {
        // A dropdown item there: a button of its own here.
        const suspend = controls.get('suspend') as Mithril.Vnode<Record<string, unknown>>;

        items.add(
          'suspend',
          <Button {...suspend.attrs} className="Button">
            {suspend.children}
          </Button>,
          10
        );
      }
    }

    items.add(
      'dismiss',
      <Button className="Button Button--primary" icon="far fa-eye-slash" loading={this.dismissing} onclick={() => this.dismiss(flag)}>
        {app.translator.trans('flarum-messages.forum.message_flag_modal.dismiss_button')}
      </Button>,
      100
    );

    return items;
  }

  /** Every report of the message goes. */
  dismiss(flag: DialogMessageFlag): Promise<void> {
    this.dismissing = true;

    return flag.delete().then(
      () => {
        // flarum/realtime sends the count, which may include reports made meanwhile.
        if (!('flarum-realtime' in flarum.extensions)) {
          app.forum.pushAttributes({ messageFlagCount: Math.max(0, (app.forum.attribute<number>('messageFlagCount') || 0) - 1) });
        }

        app.messageFlags.invalidate();
        if (!this.closed) this.hide();
      },
      () => {
        this.dismissing = false;
        m.redraw();
      }
    );
  }
}
