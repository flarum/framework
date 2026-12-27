import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type { Installed, RunMode, Updates } from '../types';
type CheckAge = 'fresh' | 'recent' | 'overdue';
export interface InstalledTabAttrs extends ComponentAttrs {
    installed: Installed[];
    updates: Updates;
    checking: boolean;
    /** Whether a run is being started, so nothing else can be. */
    starting: boolean;
    oncheck: () => void;
    onstart: (packages: string[], mode?: RunMode, repin?: boolean, nightly?: boolean) => void;
}
export default class InstalledTab extends Component<InstalledTabAttrs> {
    view(): Mithril.Children;
    items(): ItemList<Mithril.Children>;
    core(): Mithril.Children;
    /** The extensions "Update all" would update. */
    updatable(): Installed[];
    coreHasUpdate(): boolean;
    checkLine(): JSX.Element;
    checkSummary(n: number): string;
    /** How hard to ask for a new check: more than a week old, or never, gets the prompt and a primary button. */
    checkAge(): CheckAge;
    checkButton(age: CheckAge): JSX.Element;
    /** All in one run: two new versions can be impossible to install side by side, and only resolving them together finds out. */
    updateAll(): JSX.Element;
    /** The request carries only a yes: the server takes the new version from its own check, never from the browser. */
    confirmRepin(entry: Installed | Installed[], packages?: string[]): void;
    confirmRemove(e: Installed): void;
    sorted(): Installed[];
    grid(): JSX.Element;
    card(e: Installed): JSX.Element;
    cardItems(e: Installed): ItemList<Mithril.Children>;
    /** The extension's own settings page, the way the Extensions list opens it. A library has none. */
    cardLink(e: Installed): JSX.Element;
    cardIcon(e: Installed): JSX.Element;
    cardTop(e: Installed): JSX.Element[];
    cardVersion(e: Installed): JSX.Element;
    cardFoot(e: Installed): JSX.Element;
    cardTagItems(e: Installed): ItemList<Mithril.Children>;
    cardActionItems(e: Installed): ItemList<Mithril.Children>;
    update(e: Installed): void;
    showReleaseNotes(e: Installed): void;
}
export {};
