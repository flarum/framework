import type { Installed, HistoryEntry, HostReport, RollbackPayload, Run, RunMode, Updates } from '../types';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import ItemList from 'flarum/common/utils/ItemList';
import type { TabItem } from 'flarum/common/components/Tabs';
import type Mithril from 'mithril';
type CheckAge = 'fresh' | 'recent' | 'overdue';
export interface ExtensionManagerPageAttrs extends ExtensionPageAttrs {
    /** The dashboard's update banner links here with ?tab=installed. */
    tab?: string;
}
export default class ExtensionManagerPage extends ExtensionPage<ExtensionManagerPageAttrs> {
    firstLoad: boolean;
    /** Set when the first load fails or never arrives, so the page can say so. */
    loadError: string | null;
    /** The exception's own text, shown under the translated message when there is one. */
    loadErrorDetail: string | null;
    /** The 10-second safety net for the first load, cleared when the page goes. */
    protected loadTimeout: ReturnType<typeof setTimeout> | null;
    host: HostReport | null;
    installed: Installed[];
    updates: Updates;
    checking: boolean;
    history: HistoryEntry[];
    run: Run | null;
    driver: string | null;
    busy: boolean;
    stale: boolean;
    starting: boolean;
    rollbackNote: string | null;
    dismissed: boolean;
    /** An undo started from the History tab, while the run panel is dismissed. */
    rollingBack: boolean;
    /** Only the newest `/state` reply is used; see runState.requestSequence. */
    protected loads: {
        next: () => number;
        isCurrent: (ticket: number) => boolean;
        invalidate: () => void;
    };
    /** Dismissal is remembered by run, so a new run is never dismissed before it starts. */
    protected static DISMISS_KEY: string;
    protected storedDismissal(): string | null;
    protected rememberDismissed(id: string | null): void;
    protected forgetDismissed(): void;
    oninit(vnode: Mithril.Vnode<ExtensionManagerPageAttrs, this>): void;
    /** The first load, and each "Try again": guarded by the timeout, and never allowed to throw. */
    attemptLoad(): void;
    /** Gives the first load ten seconds before saying it never arrived. */
    armLoadTimeout(): void;
    /** A timer that outlives its page fires into whatever the admin opened next. */
    onremove(vnode: Mithril.VnodeDOM<ExtensionManagerPageAttrs, this>): void;
    load(): void;
    /**
     * The page around the tabs: the first load, a load that failed, and the run
     * panel. While a run is live the panel is the only thing on screen, so nobody
     * is offered a second run the server would refuse.
     */
    pageTabs(vnode: Mithril.VnodeDOM<ExtensionManagerPageAttrs, this>, tabs: TabItem[]): Mithril.Children;
    /**
     * The page's tabs, with the number of updates waiting on Installed. Finding
     * extensions is what most people open this page for, so Discover is first.
     */
    pageTabItems(): ItemList<TabItem>;
    pageTabContent(tab: string, vnode: Mithril.VnodeDOM<ExtensionManagerPageAttrs, this>): Mithril.Children;
    /** A finished run keeps its panel, and its log, until somebody dismisses it. */
    showingRun(): boolean;
    /** Whether a run is still going. */
    runIsLive(): boolean;
    /** The page's own content is suppressed only while something is happening. */
    protected hidesPage(): boolean;
    /**
     * Reloads the page, once per run and outcome, when the run changed what it is
     * running: this extension's own code, Flarum's, or a new extension the admin
     * sidebar doesn't have yet. See reloadAfter().
     */
    protected reloadIfSelf(run: Run | null): void;
    runPanel(): JSX.Element;
    rolledBack(data: RollbackPayload): void;
    /**
     * The run History may offer to undo: the latest one, which is what the
     * rollback endpoint acts on, once its panel (which has the same button) has
     * been dismissed.
     */
    undoableFromHistory(): string | null;
    rollBackFromHistory(): void;
    /**
     * Every package with a newer version, resolved together: two that each have
     * one can still be impossible to install side by side, and only asking about
     * them all finds that out before anything moves.
     */
    updateAll(): JSX.Element | null;
    /**
     * Raising a pin edits composer.json, so it is asked for in those words. The
     * request carries only a yes: the server takes the new version from its own
     * check, never from the browser.
     */
    confirmRepin(entry: Installed | Installed[], packages?: string[]): void;
    confirmRemove(e: Installed): void;
    /**
     * @param mode 'install' adds a package that is not here yet: `composer update`
     *        on one does nothing and exits 0, so the wrong mode would report success.
     */
    start(packages: string[], mode?: RunMode, repin?: boolean, nightly?: boolean): void;
    /**
     * The installed tab: whether anything is newer, then Flarum itself, then
     * anything to update, then the cards.
     */
    installedTab(): (JSX.Element | null)[];
    /** How many extensions "Update all" would update. Flarum itself has its own panel, and isn't one of them. */
    updateCount(): number;
    coreHasUpdate(): boolean;
    /** What the last check found, always with its age and what it could not check. */
    checkLine(): JSX.Element;
    /** The check line's first sentence: what the last check found. */
    checkSummary(n: number): string;
    /** How hard to ask for a new check: more than a week old, or never, gets the prompt and a primary button. */
    checkAge(): CheckAge;
    checkButton(age: CheckAge): JSX.Element;
    checkNow(): void;
    /** Anything with a newer version first. */
    sorted(): Installed[];
    cardIcon(e: Installed): JSX.Element;
    cardTop(e: Installed): JSX.Element[];
    grid(): JSX.Element;
}
export {};
