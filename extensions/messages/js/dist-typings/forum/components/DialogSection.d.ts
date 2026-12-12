import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Dialog from '../../common/models/Dialog';
import type Mithril from 'mithril';
import type MessageStreamState from '../states/MessageStreamState';
export interface IDialogStreamAttrs extends ComponentAttrs {
    dialog: Dialog;
    state: MessageStreamState;
    /** The number of the message to open on, from a permalink. */
    near?: number | null;
}
export default class DialogSection<CustomAttrs extends IDialogStreamAttrs = IDialogStreamAttrs> extends Component<CustomAttrs> {
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    view(): JSX.Element;
}
