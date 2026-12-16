import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type MessageFlagListState from '../states/MessageFlagListState';
import type Mithril from 'mithril';
export interface IMessageFlagListAttrs extends ComponentAttrs {
    state: MessageFlagListState;
}
export default class MessageFlagList<CustomAttrs extends IMessageFlagListAttrs = IMessageFlagListAttrs> extends Component<CustomAttrs> {
    oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    view(): JSX.Element | null;
}
