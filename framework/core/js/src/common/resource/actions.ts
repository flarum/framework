import type Mithril from 'mithril';
import app from '../app';
import type Model from '../Model';
import type ItemList from '../utils/ItemList';
import type { BulkActionContext } from './BulkRunner';
import type { Field } from './types';

/**
 * One operation a table offers on its rows, on its selection, or both. `run` does it per record, behind
 * a confirmation when the action is `destructive` or has a `confirmTitle`, `confirm` or `fields`.
 * `open` opens something for one record instead: rows prefer it, the selection always uses `run`.
 */
export interface ResourceAction<M extends Model = Model> {
  /** The same as its key in `resourceActions()`. */
  key: string;
  /** A function gets a record count; the toolbar passes the selection's size, skipped records included. */
  label: Mithril.Children | ((count: number) => Mithril.Children);
  icon?: string;
  className?: string;
  /** Styled as dangerous; `run` always needs a confirmation. */
  destructive?: boolean;
  /** Without one, the label is the title and `confirm` asks the question. */
  confirmTitle?: Mithril.Children | ((count: number) => Mithril.Children);
  /**
   * What confirming will do, or the question itself without a `confirmTitle`. The `delete` action's
   * also shows when deleting a row.
   */
  confirm?: Mithril.Children | ((count: number) => Mithril.Children);
  /** Default: generic texts, titled with the `label`. */
  result?: ResourceActionResult;
  /**
   * Records it returns false for get no row button and are skipped in a selection. Default: applies to
   * all.
   */
  applies?(model: M): boolean;
  /** Inputs shown in the confirmation; `run()` gets their values. */
  fields?(): ItemList<Field<M>>;
  /** Required unless the action is row-only and has `open`. */
  run?(model: M, values: Record<string, unknown>): Promise<unknown>;
  /** What clicking the action on a row does instead of `run`. Not used for the selection. */
  open?(model: M, context: ResourceActionContext<M>): void;
  /** Default `both`. */
  scope?: 'row' | 'bulk' | 'both';
}

/**
 * The texts of an action's result; a function gets the number of records it is about. An action built
 * from another one (`{ ...deleteAction(…) }`) inherits them, `result: undefined` drops them.
 */
export interface ResourceActionResult {
  /** Default: the action's `label`. */
  title?: Mithril.Children | ((count: number) => Mithril.Children);
  /** The records it succeeded for ("3 users suspended."). Default: a generic "3 entries processed." */
  done?: Mithril.Children | ((count: number) => Mithril.Children);
  /** The selected records it did not apply to. Default: a generic text. */
  skipped?: Mithril.Children | ((count: number) => Mithril.Children);
}

/** `edit()` and `delete()` are the table's own flows, `ResourceTable.edit()` and `.delete()`. */
export interface ResourceActionContext<M extends Model = Model> extends BulkActionContext<M> {
  edit(model: M): void;
  delete(model: M): void;
}

/** Opens the record's edit form, for records whose `attribute` is truthy. */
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

/**
 * Deletes records whose `attribute` is truthy. The result reports each failure, so `run` suppresses the
 * request's own error alert.
 */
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
