import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Dialog from '../../common/models/Dialog';
import type Mithril from 'mithril';
import MessageStreamState from '../states/MessageStreamState';
import ItemList from 'flarum/common/utils/ItemList';
export interface IDialogStreamAttrs extends ComponentAttrs {
    dialog: Dialog;
    onback?: () => void;
}
export default class DialogSection<CustomAttrs extends IDialogStreamAttrs = IDialogStreamAttrs> extends Component<CustomAttrs> {
    protected loading: boolean;
    protected messages: MessageStreamState;
    /**
     * The permalinked message, taken from the route once. The stream drops it
     * from the address after opening on it, and the route's own copy would
     * still say it afterwards.
     */
    protected near: number | null;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    requestParams(): any;
    view(): JSX.Element;
    /** How many of a group's groups and members the header shows before counting the rest. */
    static HEADER_AVATARS: number;
    /**
     * The other member's avatar; in a group, the groups it is addressed to and
     * then the other members, as overlapping tiles of one size, the first few
     * shown and the rest counted.
     */
    headerAvatar(): Mithril.Children;
    /**
     * Who the conversation is with: the other member, with their badges, or a
     * group's title and how many are in it, which opens the list of them.
     */
    headerInfo(): Mithril.Children;
    /**
     * Whether to say the other member can't reply: they can't send messages, and
     * the viewer can't send here either. Not to viewers who can't send at all,
     * who aren't told whether anyone else can. Never in a group, where the
     * others still can.
     */
    recipientCannotReply(): boolean;
    actionItems(): ItemList<Mithril.Children>;
    controlItems(): ItemList<Mithril.Children>;
    /** The notice of who was brought in or taken out, once the stream is at its end. */
    membersChanged(): void;
    /** Leaves the group, once the member has confirmed, and closes it. */
    leave(): Promise<void>;
}
