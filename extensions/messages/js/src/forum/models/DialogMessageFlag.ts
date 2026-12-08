import Model from 'flarum/common/Model';
import type User from 'flarum/common/models/User';

/** One message in the copy a report holds, as its reporter read it. */
export interface DialogMessageFlagCopy {
  id: number;
  number: number;
  userId: number | null;
  createdAt: string;
  editedAt: string | null;
  contentHtml: string;
  /** The message that was reported; the others are the context the reporter shared. */
  reported: boolean;
}

export default class DialogMessageFlag extends Model {
  reason() {
    return Model.attribute<string | null>('reason').call(this);
  }
  reasonDetail() {
    return Model.attribute<string | null>('reasonDetail').call(this);
  }
  createdAt() {
    return Model.attribute<Date, string>('createdAt', Model.transformDate).call(this);
  }
  excerpt() {
    return Model.attribute<string>('excerpt').call(this);
  }
  /** Only on a single report, not in the list. */
  messages() {
    return Model.attribute<DialogMessageFlagCopy[] | undefined>('messages').call(this);
  }

  user() {
    return Model.hasOne<User | null>('user').call(this);
  }
  author() {
    return Model.hasOne<User | null>('author').call(this);
  }
  /** Every open report of the same message, this one among them. */
  reports() {
    return Model.hasMany<DialogMessageFlag>('reports').call(this);
  }
  snapshotUsers() {
    return Model.hasMany<User>('snapshotUsers').call(this);
  }
}
