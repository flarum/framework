import type Model from '../Model';
import type { ResourceAction } from './actions';
import type ResourceListState from './ResourceListState';

/** Both lists are in input order. */
export interface BulkResult<M> {
  ok: M[];
  failed: { model: M; error: unknown }[];
}

/** A bulk result plus the selected records the action does not apply to. */
export interface BulkSummary<M> extends BulkResult<M> {
  skipped: M[];
}

export type BulkProgress = (done: number, total: number) => void;

/** One failure must not stop the others. */
export interface BulkRunner {
  run<M>(models: M[], operation: (model: M) => Promise<unknown>, onProgress?: BulkProgress): Promise<BulkResult<M>>;
}

export interface BulkActionContext<M extends Model = Model> {
  list: ResourceListState<M>;
  runner: BulkRunner;
  showResult(summary: BulkSummary<M>, action: ResourceAction<M>): void;
  /** Asks for a confirmation when the action needs one. Null when cancelled or when there is nothing to run. */
  runAction(action: ResourceAction<M>, models: M[]): Promise<BulkSummary<M> | null>;
}

export class ConcurrentBulkRunner implements BulkRunner {
  constructor(readonly concurrency: number = 3) {}

  async run<M>(models: M[], operation: (model: M) => Promise<unknown>, onProgress?: BulkProgress): Promise<BulkResult<M>> {
    const errors = new Map<number, unknown>();
    let next = 0;
    let done = 0;

    const worker = async (): Promise<void> => {
      while (next < models.length) {
        const index = next++;

        try {
          await operation(models[index]);
        } catch (error) {
          errors.set(index, error);
        }

        onProgress?.(++done, models.length);
      }
    };

    await Promise.all(Array.from({ length: Math.max(1, Math.min(this.concurrency, models.length)) }, worker));

    return {
      ok: models.filter((_, index) => !errors.has(index)),
      failed: [...errors].sort(([first], [second]) => first - second).map(([index, error]) => ({ model: models[index], error })),
    };
  }
}
