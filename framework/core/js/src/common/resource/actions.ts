import type Mithril from 'mithril';
import app from '../app';
import type Model from '../Model';
import type ItemList from '../utils/ItemList';
import type { BulkActionContext } from './BulkRunner';
import type { Field } from './types';

/** An operation a table offers on its rows, on its selection, or both. */
export interface ResourceAction<M extends Model = Model> {
  /** Its key in `resourceActions()`. */
  key: string;
  /** A function gets the number of records. */
  label: Mithril.Children | ((count: number) => Mithril.Children);
  icon?: string;
  className?: string;
  /** Styled as dangerous and always confirmed. */
  destructive?: boolean;
  /** Default: the `label`. */
  confirmTitle?: Mithril.Children | ((count: number) => Mithril.Children);
  /** What confirming will do, or the question itself without a `confirmTitle`. */
  confirm?: Mithril.Children | ((count: number) => Mithril.Children);
  /** Default: generic texts. */
  result?: ResourceActionResult;
  /** Records it returns false for get no row button and are skipped in a selection. */
  applies?(model: M): boolean;
  /** Inputs shown in the confirmation; `run()` gets their values. */
  fields?(): ItemList<Field<M>>;
  /** Required unless the action is row-only and has `open`. */
  run?(model: M, values: Record<string, unknown>): Promise<unknown>;
  /** What a click on a row does instead of `run`; a selection always uses `run`. */
  open?(model: M, context: ResourceActionContext<M>): void;
  /** Default `both`. */
  scope?: 'row' | 'bulk' | 'both';
}

/** The texts of an action's result; a function gets the number of records. */
export interface ResourceActionResult {
  /** Default: the action's `label`. */
  title?: Mithril.Children | ((count: number) => Mithril.Children);
  /** The records it succeeded for, e.g. "3 users suspended." */
  done?: Mithril.Children | ((count: number) => Mithril.Children);
  /** The selected records it did not apply to. */
  skipped?: Mithril.Children | ((count: number) => Mithril.Children);
}

/** `edit()` and `delete()` are the table's own flows. */
export interface ResourceActionContext<M extends Model = Model> extends BulkActionContext<M> {
  edit(model: M): void;
  delete(model: M): void;
}

/** For records whose `attribute` is truthy. */
export function editAction<M extends Model>(attribute: string): ResourceAction<M> {
  return {
    key: 'edit',
    label: app.translator.trans('core.lib.resource.bulk.edit_label'),
    icon: 'fas fa-pencil-alt',
    scope: 'row',
    applies: (model) => !!model.attribute(attribute),
    open: (model, context) => context.edit(model),
  };
}

/** For records whose `attribute` is truthy. The result reports each failure, so `run` shows no alert. */
export function deleteAction<M extends Model>(attribute: string, scope: ResourceAction<M>['scope'] = 'row'): ResourceAction<M> {
  return {
    key: 'delete',
    label: app.translator.trans('core.lib.resource.bulk.delete_label'),
    icon: 'fas fa-trash-alt',
    destructive: true,
    scope,
    confirmTitle: (count) => app.translator.trans('core.lib.resource.bulk.delete_confirmation_title', { count }),
    confirm: app.translator.trans('core.lib.resource.bulk.delete_confirmation'),
    result: {
      title: app.translator.trans('core.lib.resource.bulk.delete_result_title'),
      done: (count) => app.translator.trans('core.lib.resource.bulk.delete_result', { count }),
      skipped: (count) => app.translator.trans('core.lib.resource.bulk.delete_result_skipped', { count }),
    },
    applies: (model) => !!model.attribute(attribute),
    run: (model) => model.delete({}, { errorHandler: () => {} }),
    open: (model, context) => context.delete(model),
  };
}
