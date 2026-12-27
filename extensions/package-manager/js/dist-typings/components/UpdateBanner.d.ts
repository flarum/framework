import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type { PendingUpdate, PendingUpdatesPayload } from '../types';
/**
 * Tells an admin, on the dashboard, what has a newer version.
 *
 * The wording is careful: the check knows a newer version exists, not that it
 * will install beside everything else on the forum.
 */
export default class UpdateBanner extends Component {
    protected updates: PendingUpdatesPayload | null;
    protected dismissed: boolean;
    oninit(vnode: Mithril.Vnode<ComponentAttrs, this>): void;
    view(): JSX.Element | null;
    controlItems(): ItemList<Mithril.Children>;
    names(available: PendingUpdate[]): JSX.Element;
    /** Remembered against these packages, so the next one to fall behind is still announced. */
    protected key(): string;
    protected wasDismissed(): boolean;
    protected dismiss(): void;
}
