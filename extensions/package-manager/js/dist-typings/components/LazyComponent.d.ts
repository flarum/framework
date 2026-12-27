import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
type Loader<Attrs extends ComponentAttrs> = () => Promise<{
    default: new () => Component<Attrs, any>;
}>;
export interface LazyComponentAttrs extends ComponentAttrs {
    /** The same function on every redraw: what it loaded is remembered by it. */
    load: Loader<any>;
    componentAttrs: ComponentAttrs;
}
export default class LazyComponent extends Component<LazyComponentAttrs> {
    protected static loaded: Map<Loader<any>, new () => Component<any, any>>;
    protected failed: boolean;
    protected failures: number;
    protected retry: ReturnType<typeof setTimeout> | null;
    protected removed: boolean;
    static of<Attrs extends ComponentAttrs>(load: Loader<Attrs>, attrs: Attrs): Mithril.Children;
    static isLoaded(load: Loader<any>): boolean;
    static fetch(load: Loader<any>): Promise<void>;
    oninit(vnode: Mithril.Vnode<LazyComponentAttrs, this>): void;
    onbeforeupdate(vnode: Mithril.VnodeDOM<LazyComponentAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<LazyComponentAttrs, this>): void;
    view(): JSX.Element;
    protected load(): void;
    protected request(): void;
    protected stopRetrying(): void;
}
export {};
