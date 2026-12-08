import Modal, { type IInternalModalAttrs } from 'flarum/common/components/Modal';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type DialogMessageFlag from '../models/DialogMessageFlag';
import type { DialogMessageFlagCopy } from '../models/DialogMessageFlag';
export interface IMessageFlagModalAttrs extends IInternalModalAttrs {
    flag: DialogMessageFlag;
}
/** Shows the copies the reports hold: never the conversation, which only its members can open. */
export default class MessageFlagModal<CustomAttrs extends IMessageFlagModalAttrs = IMessageFlagModalAttrs> extends Modal<CustomAttrs> {
    protected flag: DialogMessageFlag | null;
    /** Whose copy is shown. */
    protected selected: DialogMessageFlag | null;
    protected dismissing: boolean;
    /** Closed already: a request settling now mustn't close whichever modal is open instead. */
    protected closed: boolean;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    className(): string;
    title(): string | any[];
    content(): JSX.Element | JSX.Element[];
    reports(): DialogMessageFlag[];
    /** The copy with the most context, which tells the most. */
    protected mostShared(flag: DialogMessageFlag): DialogMessageFlag;
    reportItem(report: DialogMessageFlag): Mithril.Children;
    copyItem(message: DialogMessageFlagCopy): Mithril.Children;
    actionItems(flag: DialogMessageFlag): ItemList<Mithril.Children>;
    /** Every report of the message goes. */
    dismiss(flag: DialogMessageFlag): Promise<void>;
}
