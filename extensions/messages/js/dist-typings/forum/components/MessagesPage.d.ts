import Page, { IPageAttrs } from 'flarum/common/components/Page';
import Mithril from 'mithril';
import Dialog from '../../common/models/Dialog';
import Stream from 'flarum/common/utils/Stream';
import ItemList from 'flarum/common/utils/ItemList';
import MessageStreamState from '../states/MessageStreamState';
export interface IMessagesPageAttrs extends IPageAttrs {
}
export default class MessagesPage<CustomAttrs extends IMessagesPageAttrs = IMessagesPageAttrs> extends Page<CustomAttrs> {
    protected selectedDialog: Stream<Dialog | null>;
    protected currentDialogId: string | null;
    protected loadingDialog: boolean;
    protected messages: MessageStreamState | null;
    /**
     * The permalinked message, taken from the route once. The stream drops it
     * from the address after opening on it, and the route's own copy would
     * still say it afterwards.
     */
    protected near: number | null;
    protected sizeObserver: ResizeObserver | null;
    protected screen: string | null;
    protected onResize: () => void;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    dialogRequestParams(): {
        include: string;
    };
    /**
     * @param page The page this was asked for on: the member may have gone
     *             elsewhere by the time the list or the conversation loads.
     */
    protected initDialog(page?: import("flarum/common/states/PageState").default): Promise<void>;
    messageRequestParams(dialog: Dialog): any;
    /** Brings in the notice of a change to the conversation, once the stream is at its end. */
    dialogChanged(): void;
    oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    /**
     * Fits the list and the conversation to the screen, so that only they
     * scroll: a scrolling area inside a scrolling page is hard to find and use
     * on a touch screen. What is above them varies, so it is measured.
     */
    fitToViewport(): void;
    onupdate(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    view(): JSX.Element;
    hero(): Mithril.Children;
    contentItems(): ItemList<Mithril.Children>;
    /**
     * Build an item list for the part of the toolbar which is concerned with how
     * the results are displayed. By default this is just a select box to change
     * the way discussions are sorted.
     */
    viewItems(): ItemList<Mithril.Children>;
    /**
     * Build an item list for the part of the toolbar which is about taking action
     * on the results. By default, this is just a "mark all as read" button.
     */
    actionItems(): ItemList<Mithril.Children>;
}
