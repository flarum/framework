import type { Installed, HistoryEntry, HostReport, RollbackPayload, Run, RunMode, StepPayload, Updates } from '../types';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import ItemList from 'flarum/common/utils/ItemList';
import type { TabItem } from 'flarum/common/components/Tabs';
import type Mithril from 'mithril';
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
    protected installedFilter: string;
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
    protected left: boolean;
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
    /** Fetched alongside the page's state, or the open tab would wait for one and then the other. */
    protected preloadTab(tab: unknown): void;
    /** The first load, and each "Try again": guarded by the timeout, and never allowed to throw. */
    attemptLoad(): void;
    /** Gives the first load ten seconds before saying it never arrived. */
    armLoadTimeout(): void;
    /** A timer that outlives its page fires into whatever the admin opened next. */
    onremove(vnode: Mithril.VnodeDOM<ExtensionManagerPageAttrs, this>): void;
    load(onSettled?: () => void): void;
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
    /** The content of one of this page's own tabs, or null for a tab that isn't one. */
    protected managerTab(tab: string): Mithril.Children;
    discoverTab(): Mithril.Children;
    installedTab(): Mithril.Children;
    selectInstalledFilter(filter: string): void;
    historyTab(): Mithril.Children;
    sourcesTab(): Mithril.Children;
    hostTab(): Mithril.Children;
    /** A finished run keeps its panel, and its log, until somebody dismisses it. */
    showingRun(): boolean;
    /** Whether a run is still going. */
    runIsLive(): boolean;
    /** The page's own content is suppressed only while something is happening. */
    protected hidesPage(): boolean;
    /**
     * Reloads the page, once per run and outcome, when the run changed what it is
     * running or installed. The admin sidebar is built from the page payload.
     * See reloadAfter().
     */
    protected reloadIfSelf(run: Run | null): void;
    runPanel(): Mithril.Children;
    /** Rejects when the page was left meanwhile: a run it started then would have nothing to move it along. */
    protected runPanelReady(): Promise<void>;
    dismissRun(): void;
    runProgressed(data: StepPayload): void;
    runEnded(run: Run | null): void;
    rolledBack(data: RollbackPayload): void;
    /**
     * The run History may offer to undo: the latest one, which is what the
     * rollback endpoint acts on, once its panel (which has the same button) has
     * been dismissed.
     */
    undoableFromHistory(): string | null;
    /** The latest run and why it cannot be undone, where History would otherwise offer it. */
    undoRefusedInHistory(): {
        id: string;
        reason: string;
    } | null;
    rollBackFromHistory(): void;
    /**
     * @param mode 'install' adds a package that is not here yet: `composer update`
     *        on one does nothing and exits 0, so the wrong mode would report success.
     */
    start(packages: string[], mode?: RunMode, repin?: boolean, nightly?: boolean): void;
    /** Updates across the installed inventory, excluding Flarum itself. */
    updateCount(): number;
    checkNow(): void;
}
