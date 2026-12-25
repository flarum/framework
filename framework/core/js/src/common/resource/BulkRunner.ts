import type Model from '../Model';
import type { ResourceAction } from './actions';
import type ResourceListState from './ResourceListState';

/** The outcome of one operation over many records, both lists in input order. */
export interface BulkResult<M> {
  ok: M[];
  failed: { model: M; error: unknown }[];
}

/** A bulk result plus the selected records the action does not apply to. */
export interface BulkSummary<M> extends BulkResult<M> {
  skipped: M[];
}

export type BulkProgress = (done: number, total: number) => void;

/** One failure must not stop the others. A table picks its runner in `ResourceTable.bulkRunner()`. */
export interface BulkRunner {
  run<M>(models: M[], operation: (model: M) => Promise<unknown>, onProgress?: BulkProgress): Promise<BulkResult<M>>;
}

export interface BulkActionContext<M extends Model = Model> {
  list: ResourceListState<M>;
  runner: BulkRunner;
  showResult(summary: BulkSummary<M>, action: ResourceAction<M>): void;
  /**
   * Run the action over `models`, after a confirmation when it needs one. Resolves to null when
   * cancelled, without `models`, or when the action has no `run`.
   */
  runAction(action: ResourceAction<M>, models: M[]): Promise<BulkSummary<M> | null>;
}

/** The default `concurrency` stays well inside browser and server connection limits. */
export class ConcurrentBulkRunner implements BulkRunner {
  constructor(readonly concurrency: number = 3) {}

  async run<M>(models: M[], operation: (model: M) => Promise<unknown>, onProgress?: BulkProgress): Promise<BulkResult<M>> {
    const outcomes: ({ ok: true } | { ok: false; error: unknown })[] = new Array(models.length);
    let next = 0;
    let done = 0;

    const worker = async (): Promise<void> => {
      while (next < models.length) {
        const index = next++;

        try {
          await operation(models[index]);
          outcomes[index] = { ok: true };
        } catch (error) {
          outcomes[index] = { ok: false, error };
        }

        onProgress?.(++done, models.length);
      }
    };

    await Promise.all(Array.from({ length: Math.max(1, Math.min(this.concurrency, models.length)) }, worker));

    const result: BulkResult<M> = { ok: [], failed: [] };

    outcomes.forEach((outcome, index) => {
      if (outcome.ok) result.ok.push(models[index]);
      else result.failed.push({ model: models[index], error: outcome.error });
    });

    return result;
  }
}
