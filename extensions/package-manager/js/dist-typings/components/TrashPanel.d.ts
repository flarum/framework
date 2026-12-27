import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
import type { TrashPayload } from '../types';
type TrashAction = 'settings' | 'prune';
/**
 * The rollback copies: how much room they take, how long they are kept, and a
 * button to tidy them now.
 *
 * The confirmation quotes what the server worked out, and the server works it
 * out again when it prunes: the browser never sends a list of what to remove.
 */
export default class TrashPanel extends Component {
    protected loading: boolean;
    /** The change waiting for the server. */
    protected busy: TrashAction | null;
    protected data: TrashPayload | null;
    /** Why the copies could not be read at all, when they could not. */
    protected loadError: string | null;
    protected keepDays: string;
    protected keepRuns: string;
    oninit(vnode: Mithril.Vnode<ComponentAttrs, this>): void;
    view(): JSX.Element;
    confirmPrune(d: TrashPayload): void;
    load(): void;
    /** A change: its outcome is announced through Flarum's alerts, and a refusal in the server's own words. */
    send(body: {
        action: TrashAction;
    } & Record<string, string>, doneText?: string): void;
    protected show(data: TrashPayload): void;
}
export {};
