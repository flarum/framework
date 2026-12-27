import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type { HistoryEntry, Installed, RunState } from '../types';
export interface HistoryTabAttrs extends ComponentAttrs {
    history: HistoryEntry[];
    installed: Installed[];
    /** The id of the entry that can still be undone, if any: see ExtensionManagerPage.undoableFromHistory. */
    undoable?: string | null;
    /** The entry that can no longer be undone, and why: see ExtensionManagerPage.undoRefusedInHistory. */
    undoRefused?: {
        id: string;
        reason: string;
    } | null;
    rollingBack?: boolean;
    onundo?: () => void;
}
/** What changed on this forum, and when. */
export default class HistoryTab extends Component<HistoryTabAttrs> {
    view(): JSX.Element;
    /** Each package's name for people. One no longer installed has none, and goes by its package name. */
    names(): Record<string, string>;
    entry(entry: HistoryEntry, names: Record<string, string>): JSX.Element;
    entryItems(entry: HistoryEntry, names: Record<string, string>): ItemList<Mithril.Children>;
    /** The packages somebody asked for lead; what came along with them follows. */
    changes(entry: HistoryEntry, names: Record<string, string>): JSX.Element;
    protected outcome(entry: HistoryEntry): string | any[];
    protected tone(state: RunState): string;
}
