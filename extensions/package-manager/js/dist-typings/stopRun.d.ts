import type { StepPayload } from './types';
export declare function confirmStop(onconfirm: () => void): void;
/** Names the run the admin confirmed, so a newer run is never stopped by mistake. */
export declare function requestStop(runId: string): Promise<StepPayload>;
