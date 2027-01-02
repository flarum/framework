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

export function forCount(text: ResourceAction['label'], count: number): Mithril.Children {
  return typeof text === 'function' ? text(count) : text;
}

export function actionLabel<M extends Model>(action: ResourceAction<M>, count: number): Mithril.Children {
  return forCount(action.label, count);
}

export function actionTitle<M extends Model>(action: ResourceAction<M>, count: number): Mithril.Children {
  return forCount(action.confirmTitle ?? action.label, count);
}

/** A `confirmTitle` already asks the question. */
export function actionConfirmation<M extends Model>(action: ResourceAction<M>, count: number): Mithril.Children {
  if (action.confirm != null || action.confirmTitle != null) return forCount(action.confirm, count);

  return app.translator.trans('core.lib.resource.bulk.confirmation', { count, label: actionLabel(action, count) });
}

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

const running = new WeakMap<ResourceListState<any>, Map<string, ActionRun[]>>();

function runsOf(list: ResourceListState<any>, key: string): ActionRun[] {
  return running.get(list)?.get(key) ?? [];
}

export function isActionRunning(list: ResourceListState<any>, key?: string, model?: Model): boolean {
  if (key === undefined) return [...(running.get(list)?.values() ?? [])].some((runs) => runs.length > 0);

  const id = model?.id();

  return runsOf(list, key).some((run) => id === undefined || run.ids.has(id));
}

/** While the action runs for any of the records, another call gets that run's summary instead. */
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
