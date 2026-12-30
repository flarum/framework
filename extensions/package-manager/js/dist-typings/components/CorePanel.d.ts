import type { Preflight, Verdict } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
interface CoreAttrs extends ComponentAttrs {
    starting: boolean;
    /** When the page's update check last ran; a new one means this panel asks again. */
    checkedAt: number | null;
    onbegin: (packages: string[]) => void;
    onnightly: () => void;
}
/**
 * Flarum itself: which version, and what updating it would do to each extension,
 * by name, before anything is pressed.
 *
 * The pre-flight arrives in two parts. What composer.lock can answer is instant;
 * the rest costs an HTTP call per extension, so it is asked for in batches.
 */
export default class CorePanel extends Component<CoreAttrs> {
    protected loading: boolean;
    protected current: string | null;
    protected newest: {
        from: string;
        to: string;
    } | null;
    protected preflight: Preflight | null;
    protected checking: boolean;
    protected failed: boolean;
    protected seenCheck: number | null;
    oninit(vnode: Mithril.Vnode<CoreAttrs, this>): void;
    onupdate(): void;
    view(): JSX.Element;
    items(): ItemList<Mithril.Children>;
    head(): JSX.Element;
    nightly(): JSX.Element;
    /**
     * Whether the pre-flight has answered, and nothing it found blocks the update.
     *
     * A pre-flight that failed to load counts as not answered. Extensions that
     * could not be checked don't block: their rows say so.
     */
    ready(): boolean;
    confirmUpdate(): void;
    confirmNightly(): void;
    summary(): JSX.Element | null;
    /** What may stop or break the update without blocking it. With any of these, the pre-flight is no all-clear. */
    warningItems(p: Preflight): ItemList<Mithril.Children>;
    packagesWarning(intro: Mithril.Children, packages: {
        package: string;
        note: Mithril.Children;
    }[]): JSX.Element;
    rows(): JSX.Element | null;
    blocked(): number;
    /**
     * Core and every extension that has to move with it, resolved together:
     * Composer would refuse core alone while the extensions still require the old one.
     */
    packagesToUpdate(): string[];
    load(): void;
    runPreflight(target: string): void;
    /** One batch at a time, so no single request can cause a burst of outbound calls. */
    resolve(pending: string[], target: string): void;
    applyVerdicts(verdicts: Record<string, Verdict>): void;
}
export {};
