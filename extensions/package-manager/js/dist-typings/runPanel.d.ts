export declare const loadRunPanel: () => Promise<typeof import("./components/RunPanel")>;
/**
 * Waited for before a run is started, never after: the browser may be all that
 * moves a run along, and it does that from the panel.
 */
export declare function runPanelReady(): Promise<void>;
