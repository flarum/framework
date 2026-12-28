import type { RollbackPayload, Run, StepPayload } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';
export interface RunPanelAttrs extends ComponentAttrs {
    run: Run | null;
    driver: string | null;
    busy: boolean;
    stale: boolean;
    rollbackNote: string | null;
    onprogress: (data: StepPayload) => void;
    ondone: (run: Run | null) => void;
    onrollback: (data: RollbackPayload) => void;
    ondismiss: () => void;
}
/**
 * What is happening, while it happens: the phase, the item, every line of the
 * log, and which driver is doing the work.
 *
 * It never shows progress it has not been told about. When another driver holds
 * the run, it says so.
 */
export default class RunPanel extends Component<RunPanelAttrs> {
    /** Consecutive failed polls. A host hiccup is not a failed update. */
    protected misses: number;
    protected polling: boolean;
    protected rollingBack: boolean;
    /** True once we have fallen back to reading progress instead of driving it. */
    protected watching: boolean;
    /** The HTTP status of the last failed drive, so the panel can be specific. */
    protected lastStatus: number | null;
    /** What the last failure means and what to do next — see runState.pollOutcome. */
    protected outcome: import("../runState").PollOutcome;
    /** One alert for a run of failed polls, not one per poll. */
    protected pollAlert: {
        handler: (e: RequestError) => void;
        clear: () => void;
    };
    /** Stopped trying after PAUSE_AFTER failures; Keep trying starts again. */
    protected paused: boolean;
    /** The forum answered "the new files are going in": seconds, not a failure. */
    protected swapping: boolean;
    protected stopping: boolean;
    /** The run Stop was pressed on: a pending stop never carries over to another. */
    protected stoppedRun: string | null;
    /** Consecutive failures to read progress (GET /state) too. */
    protected failedReads: number;
    /** The run the loop is following, so a new one starts with a clean slate. */
    protected following: string | null;
    /** The run whose abandoned packages the live region has already announced. */
    protected abandonedSaid: string | null;
    oncreate(vnode: Mithril.VnodeDOM<RunPanelAttrs, this>): void;
    onupdate(vnode: Mithril.VnodeDOM<RunPanelAttrs, this>): void;
    protected follow(): void;
    onremove(): void;
    /** Which extensions this run is for: the names, or the first few and a count. */
    target(packages: string[]): string;
    abandoned(run: Run): JSX.Element | null;
    view(): JSX.Element | null;
    items(run: Run): ItemList<Mithril.Children>;
    head(run: Run): JSX.Element;
    title(run: Run, target: string): Mithril.Children;
    errorItems(run: Run): ItemList<Mithril.Children>;
    noticeItems(run: Run): ItemList<Mithril.Children>;
    notice(content: Mithril.Children, type?: 'info' | 'warning', controls?: Mithril.Children[]): JSX.Element;
    pausedNotice(): JSX.Element;
    pausedControlItems(): ItemList<Mithril.Children>;
    /** Says which problem: an expired session (400 or 401) needs a reload, and says nothing about the update. */
    unreachable(): Mithril.Children;
    /** On a finished run undoing is the last resort, so Dismiss leads and Undo is a quiet link. */
    actionItems(run: Run): ItemList<Mithril.Children>;
    /** The live region's sentence: progress while running, the outcome once it ends, nothing for a failure (the alert says it). */
    announcement(run: Run): string;
    abandonedNews(run: Run): string;
    progress(run: Run): string;
    /** A removal downloads nothing, so it has no Downloading step. */
    shownPhases(run: Run): string[];
    phases(run: Run): JSX.Element;
    bar(run: Run): JSX.Element;
    protected filesGoingIn(e: RequestError): boolean;
    /** "The new files are going in" is the update working, not a failure to alert about. */
    protected pollFailed(e: RequestError): void;
    poll(): void;
    tick(): void;
    /**
     * Read-only progress, for when we cannot drive.
     *
     * Keeps polling on the same backoff so a transient failure recovers into
     * driving again by itself.
     */
    protected watch(): void;
    keepTrying(): void;
    stop(runId: string): void;
    /** Undoing a run is asked for, finished or failed, and says whether the database goes back too. */
    confirmRollback(run: Run): void;
    rollback(runId: string): void;
}
