import type Mithril from 'mithril';
import app from '../app';
import type Model from '../Model';
import type { ResourceAction } from './actions';
import type { BulkActionContext, BulkProgress, BulkSummary } from './BulkRunner';
import type ResourceListState from './ResourceListState';

export function isRowAction<M extends Model>(action: ResourceAction<M>): boolean {
  return action.scope !== 'bulk' && !!(action.open || action.run);
}

export function isBulkAction<M extends Model>(action: ResourceAction<M>): boolean {
  return action.scope !== 'row' && !!action.run;
}

function forCount(text: ResourceAction['label'], count: number): Mithril.Children {
  return typeof text === 'function' ? text(count) : text;
}

export function actionLabel<M extends Model>(action: ResourceAction<M>, count: number): Mithril.Children {
  return forCount(action.label, count);
}

/** The confirmation's title for `count` records: the action's `confirmTitle`, else its label. */
export function actionTitle<M extends Model>(action: ResourceAction<M>, count: number): Mithril.Children {
  return forCount(action.confirmTitle ?? action.label, count);
}

/**
 * The confirmation text for `count` records: the action's `confirm`, else a generic question unless
 * `confirmTitle` already asks one.
 */
export function actionConfirmation<M extends Model>(action: ResourceAction<M>, count: number): Mithril.Children {
  if (action.confirm != null || action.confirmTitle != null) return forCount(action.confirm, count);

  return app.translator.trans('core.lib.resource.bulk.confirmation', { count, label: actionLabel(action, count) });
}

/** Whether the action asks before it runs: destructive, or with a `confirmTitle`, `confirm` or `fields`. */
export function needsConfirmation<M extends Model>(action: ResourceAction<M>): boolean {
  return !!action.destructive || action.confirmTitle != null || action.confirm != null || !!action.fields;
}

export function partitionByAction<M extends Model>(action: ResourceAction<M>, models: M[]): { applicable: M[]; skipped: M[] } {
  const applicable: M[] = [];
  const skipped: M[] = [];

  models.forEach((model) => (!action.applies || action.applies(model) ? applicable : skipped).push(model));

  return { applicable, skipped };
}

interface ActionRun {
  ids: Set<string>;
  promise: Promise<BulkSummary<any>>;
}

/** The runs in flight per list and action key. */
const running = new WeakMap<ResourceListState<any>, Map<string, ActionRun[]>>();

function runsOf(list: ResourceListState<any>, key: string): ActionRun[] {
  return running.get(list)?.get(key) ?? [];
}

/**
 * Whether an action is running on the list: any action without `key`, else that action, for
 * `model` when given.
 */
export function isActionRunning(list: ResourceListState<any>, key?: string, model?: Model): boolean {
  const keys = running.get(list);

  if (!keys) return false;
  if (key === undefined) return [...keys.values()].some((runs) => runs.length > 0);

  const id = model?.id();

  return runsOf(list, key).some((run) => id === undefined || run.ids.has(id));
}

/**
 * Runs the action over the applicable records through `context.runner`, shows the summary through
 * `context.showResult()` and refreshes the list: `gotoAfterRemoval()` with the number of records
 * that no longer exist (0 reloads the page). A failed reload has already shown its error. While
 * the action runs for any of the records, another call resolves to that run's summary instead.
 */
export function executeAction<M extends Model>(
  action: ResourceAction<M>,
  applicable: M[],
  skipped: M[],
  values: Record<string, unknown>,
  context: BulkActionContext<M>,
  onProgress?: BulkProgress
): Promise<BulkSummary<M>> {
  const { list } = context;
  const ids = new Set(applicable.map((model) => model.id()!));
  const busy = runsOf(list, action.key).find((run) => [...ids].some((id) => run.ids.has(id)));

  if (busy) return busy.promise;

  const keys = running.get(list) ?? new Map<string, ActionRun[]>();
  const runs = keys.get(action.key) ?? [];
  const run: ActionRun = { ids, promise: Promise.resolve() as Promise<any> };

  running.set(list, keys.set(action.key, runs));
  runs.push(run);
  m.redraw();

  run.promise = (async () => {
    try {
      const result = applicable.length
        ? await context.runner.run(applicable, (model) => action.run!(model, values), onProgress)
        : { ok: [], failed: [] };
      const summary: BulkSummary<M> = { ...result, skipped };

      context.showResult(summary, action);
      await list.gotoAfterRemoval(result.ok.filter((model) => !model.exists).length).catch(() => {});

      return summary;
    } finally {
      runs.splice(runs.indexOf(run), 1);
      m.redraw();
    }
  })();

  return run.promise;
}
