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

export default class DialogSection<CustomAttrs extends IDialogStreamAttrs = IDialogStreamAttrs> extends Component<CustomAttrs> {
  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    // Again when shown again, as after the list was sorted: what came while it
    // was gone wasn't taken in.
    this.attrs.state.refresh();
  }

  view() {
    return (
      <div className={classList('DialogSection', { 'DialogSection--group': this.attrs.dialog.isGroup() })}>
        <MessageStream dialog={this.attrs.dialog} state={this.attrs.state} near={this.attrs.near} />
      </div>
    );
  }
}
