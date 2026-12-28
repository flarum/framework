import Model from 'flarum/common/Model';
import User from 'flarum/common/models/User';

export default class ErasureRequest extends Model {
  status() {
    return Model.attribute<string>('status').call(this);
  }

  reason() {
    return Model.attribute<string>('reason').call(this);
  }

  createdAt() {
    return Model.attribute('createdAt', Model.transformDate).call(this);
  }

  userConfirmedAt() {
    return Model.attribute('userConfirmedAt', Model.transformDate).call(this);
  }

  processedAt() {
    return Model.attribute('processedAt', Model.transformDate).call(this);
  }

  autoAttempts() {
    return Model.attribute<number>('autoAttempts').call(this);
  }

  processorComment() {
    return Model.attribute<string>('processorComment').call(this);
  }

  processedMode() {
    return Model.attribute<string>('processedMode').call(this);
  }

  /** Whether a moderator chose `processedMode`. */
  modeChosen() {
    return Model.attribute<boolean>('modeChosen').call(this);
  }

  /** Whether the request still awaits the user's confirmation or processing. */
  isOpen(): boolean {
    const status = this.status();

    return (
      status === 'awaiting_user_confirmation' ||
      status === 'user_confirmed' ||
      status === 'processing' ||
      (status === 'manual' && !this.processedAt())
    );
  }

  /** The status as the user who made the request sees it: a manual request is processing until a moderator completes it. */
  statusForUser(): string {
    const status = this.status();

    if (status === 'manual') {
      return this.processedAt() ? 'processed' : 'processing';
    }

    return status;
  }

  user() {
    return Model.hasOne<User>('user').call(this);
  }

  processedBy() {
    return Model.hasOne<User>('processedBy').call(this);
  }
}
