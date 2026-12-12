import Model, { type ModelIdentifier } from 'flarum/common/Model';
import User from 'flarum/common/models/User';
import type Group from 'flarum/common/models/Group';
import DialogMessage from './DialogMessage';
import app from 'flarum/common/app';

export interface DialogReadReceipts {
  /** Null until the viewer has written something with receipts. */
  members: number | null;
  /** Messages up to this one predate read receipts. */
  after: number;
  readers: { userId: string; messageId: number }[];
}

export default class Dialog extends Model {
  title() {
    return Model.attribute<string>('title').call(this);
  }
  type() {
    return Model.attribute<string>('type').call(this);
  }
  /** What members have named a group, where the forum allows it; the title already uses it. */
  name() {
    return Model.attribute<string | null | undefined>('name').call(this);
  }
  canRename() {
    return Model.attribute<boolean | undefined>('canRename').call(this);
  }
  lastMessageAt() {
    return Model.attribute<Date, string>('lastMessageAt', Model.transformDate).call(this);
  }
  createdAt() {
    return Model.attribute<Date, string>('createdAt', Model.transformDate).call(this);
  }

  users() {
    return Model.hasMany<User>('users').call(this);
  }
  groups() {
    return Model.hasMany<Group>('groups').call(this);
  }
  firstMessage() {
    return Model.hasOne<DialogMessage>('firstMessage').call(this);
  }
  lastMessage() {
    return Model.hasOne<DialogMessage>('lastMessage').call(this);
  }

  /**
   * The id of this dialog's first or last message, when it has one.
   *
   * A dialog can be left without either, for instance when the message one of
   * them pointed at was deleted, so every caller has to cope with the
   * relationship being absent rather than reading straight through it.
   */
  messageRelationshipId(name: 'firstMessage' | 'lastMessage'): string | undefined {
    return (this.data.relationships?.[name]?.data as ModelIdentifier | undefined)?.id;
  }

  unreadCount() {
    return Model.attribute<number>('unreadCount').call(this);
  }
  lastMessageId() {
    return Model.attribute<number>('lastMessageId').call(this);
  }
  lastReadMessageId() {
    return Model.attribute<number>('lastReadMessageId').call(this);
  }
  lastReadAt() {
    return Model.attribute<Date, string>('lastReadAt', Model.transformDate).call(this);
  }

  /** Null when the viewer doesn't share theirs; loaded only with the conversation's messages. */
  readReceipts() {
    return Model.attribute<DialogReadReceipts | null | undefined>('readReceipts').call(this);
  }
  /** Only with `include=readers`. */
  readers() {
    return Model.hasMany<User>('readers').call(this);
  }

  /** Everyone in it can reply: someone allowed to message users without messaging permission has. */
  anyoneCanReply() {
    return Model.attribute<boolean>('anyoneCanReply').call(this);
  }
  canSendMessage() {
    return Model.attribute<boolean>('canSendMessage').call(this);
  }

  /** Started with several recipients at once. Still a group once members have left, however few remain. */
  isGroup(): boolean {
    return this.type() === 'group';
  }

  /** In a direct conversation, the other member. In a group, the first of them; see recipients(). */
  recipient() {
    let users = this.users();

    return !users ? null : users.find((user) => user && user.id() !== app.session.user!.id());
  }

  canAddMembers() {
    return Model.attribute<boolean | undefined>('canAddMembers').call(this);
  }

  canRemoveMembers() {
    return Model.attribute<boolean | undefined>('canRemoveMembers').call(this);
  }

  canRemoveAdministrators() {
    return Model.attribute<boolean | undefined>('canRemoveAdministrators').call(this);
  }

  /** Every member but the viewer, once the members are known. */
  recipients(): User[] {
    return (this.users() || []).filter((user) => user && user.id() !== app.session.user?.id()) as User[];
  }
}
