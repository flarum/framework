import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Dialog from '../../common/models/Dialog';
import type Mithril from 'mithril';
import MessageStream from './MessageStream';
import type MessageStreamState from '../states/MessageStreamState';
import classList from 'flarum/common/utils/classList';

export interface IDialogStreamAttrs extends ComponentAttrs {
  dialog: Dialog;
  state: MessageStreamState;
  /** The number of the message to open on, from a permalink. */
  near?: number | null;
}

/** The open conversation's messages. The page's hero heads it. */
export default class DialogSection<CustomAttrs extends IDialogStreamAttrs = IDialogStreamAttrs> extends Component<CustomAttrs> {
  view() {
    return (
      <div className={classList('DialogSection', { 'DialogSection--group': this.attrs.dialog.isGroup() })}>
        <MessageStream dialog={this.attrs.dialog} state={this.attrs.state} near={this.attrs.near} />
      </div>
    );
  }
}
