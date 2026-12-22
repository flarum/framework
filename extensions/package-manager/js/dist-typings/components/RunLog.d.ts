import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
export interface RunLogAttrs extends ComponentAttrs {
    lines: string[];
    open: boolean;
}
/**
 * Follows the newest line until the reader scrolls up. Opens on a failure,
 * where the log is the evidence.
 */
export default class RunLog extends Component<RunLogAttrs> {
    protected box: HTMLElement | null;
    protected resized: ResizeObserver | null;
    protected following: boolean;
    /** Lines in the log when the reader scrolled up. */
    protected seen: number;
    /** Whether lines are out of sight below, for the fade. */
    protected more: boolean;
    oncreate(vnode: Mithril.VnodeDOM<RunLogAttrs, this>): void;
    onupdate(vnode: Mithril.VnodeDOM<RunLogAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<RunLogAttrs, this>): void;
    view(): JSX.Element;
    protected scrolled(e: Event & {
        redraw?: boolean;
    }): void;
    protected follow(): void;
    protected settle(): void;
}
