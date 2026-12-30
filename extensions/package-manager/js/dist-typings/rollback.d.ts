import type { RollbackPayload, Run } from './types';
/**
 * Asks before undoing a run, and says whether the database goes back too.
 * Every undo an admin starts comes through here.
 */
export declare function confirmRollback(run: Run, onconfirm: () => void): void;
/** Names the run the admin confirmed: the endpoint only acts on the latest. A refusal is shown as the server's words. */
export declare function requestRollback(runId: string): Promise<RollbackPayload>;
