import type Mithril from 'mithril';
import app from '../app';
import type Model from '../Model';
import type ItemList from '../utils/ItemList';
import type { BulkActionContext } from './BulkRunner';
import type { Field } from './types';

/**
 * One operation a table offers on its rows, on its selection, or both. `ResourceDefinition`'s
 * `resourceActions()` lists them; `ResourceTable` renders a row button for each row-scoped action
 * that `applies()` to the record and a toolbar button for each bulk-scoped one.
 *
 * An action either runs per record (`run`, through the table's `BulkRunner`, behind
 * `ResourceActionModal` when it is `destructive` or has a `confirmTitle`, `confirm` or
 * `fields`, then `BulkResultModal`), or opens something for one record (`open`, e.g. the edit form).
 * A row uses `open` when given, the selection always uses `run`, so a `bulk`/`both` action needs `run`.
 */
export interface ResourceAction<M extends Model = Model> {
  /** Its identity, the same as its key in `resourceActions()`; no text depends on it. */
  key: string;
  /** A function gets the number of records it would run for: 1 on a row, the selection's size on the toolbar. */
  label: Mithril.Children | ((count: number) => Mithril.Children);
  icon?: string;
  /** Added to the row and toolbar buttons. */
  className?: string;
  /** Destructive styling + confirmation required. */
  destructive?: boolean;
  /** The question, kept short ("Delete 3 entries?"). Without one, the label is the title and `confirm` asks it. */
  confirmTitle?: Mithril.Children | ((count: number) => Mithril.Children);
  /**
   * What confirming will do and what it leaves alone, or the question itself without a
   * `confirmTitle`; a function gets the count of applicable records. The `delete` action's also
   * shows when deleting a row, below the record's name.
   */
  confirm?: Mithril.Children | ((count: number) => Mithril.Children);
  /** What the result dialog says; see `ResourceActionResult`. */
  result?: ResourceActionResult;
  /** Per-record applicability; records failing it are `skipped`. Default: all. */
  applies?(model: M): boolean;
  /** Extra inputs collected in the confirmation modal (same Field/InputSpec machinery as forms). Values passed to run(). */
  fields?(): ItemList<Field<M>>;
  /** One operation per record, run through the BulkRunner. Required unless the action is row-only and has `open`. */
  run?(model: M, values: Record<string, unknown>): Promise<unknown>;
  /**
   * What clicking the action on a row does instead of confirm + `run`, e.g. open a form. Not used
   * for the selection.
   */
  open?(model: M, context: ResourceActionContext<M>): void;
  /** Whether to offer it on rows (`row`), on the selection (`bulk`), or both. Default both. */
  scope?: 'row' | 'bulk' | 'both';
}

/**
 * The texts of an action's result, each optional; a function gets the number of records it is about.
 * An action built from another one (`{ ...deleteAction(…) }`) replaces them, or drops them with
 * `result: undefined`.
 */
export interface ResourceActionResult {
  /** Default: the action's `label`. */
  title?: Mithril.Children | ((count: number) => Mithril.Children);
  /** The records it succeeded for ("3 users suspended."). Default: a generic "3 entries processed." */
  done?: Mithril.Children | ((count: number) => Mithril.Children);
  /** The selected records it did not apply to. Default: a generic text. */
  skipped?: Mithril.Children | ((count: number) => Mithril.Children);
}

/**
 * What an action's `open()` gets from the table: the bulk context plus the table's own edit and
 * delete flows (`ResourceTable.edit()` / `.delete()`), which subclasses replace.
 */
export interface ResourceActionContext<M extends Model = Model> extends BulkActionContext<M> {
  edit(model: M): void;
  delete(model: M): void;
}

/**
 * The built-in row action that opens the record's edit form (`context.edit()`), for records whose
 * `attribute` is truthy.
 */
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
 * The built-in delete, for records whose `attribute` is truthy, on rows unless `scope` says
 * otherwise: a row opens the table's delete modal (`context.delete()`), the selection deletes one
 * request per record (so an extension's replaced `Delete` endpoint runs per record), the
 * per-request error alert suppressed since the summary reports each failure.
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
