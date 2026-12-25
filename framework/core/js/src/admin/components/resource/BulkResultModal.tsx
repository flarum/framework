import app from '../../app';
import Button from '../../../common/components/Button';
import Modal, { type IInternalModalAttrs } from '../../../common/components/Modal';
import type Model from '../../../common/Model';
import ItemList from '../../../common/utils/ItemList';
import RequestError from '../../../common/utils/RequestError';
import type { ResourceAction } from '../../../common/resource/actions';
import { forCount } from '../../../common/resource/runAction';
import type { BulkSummary } from '../../../common/resource/BulkRunner';
import type Mithril from 'mithril';
import type ResourceDefinition from '../../../common/resource/ResourceDefinition';
import recordLabel from '../../../common/resource/recordLabel';

export interface BulkResultModalAttrs<M extends Model = Model> extends IInternalModalAttrs {
  summary: BulkSummary<M>;
  /** Names the records with its `recordLabel()`; without it, they get the default label. */
  definition?: ResourceDefinition<M>;
  action: ResourceAction<M>;
}

/** The records that failed for the same reason. */
export interface FailureGroup<M> {
  /** The JSON:API error `code`, else its `detail`, else `unknown`. */
  key: string;
  reason: Mithril.Children;
  models: M[];
}

/**
 * The outcome of a `ResourceAction`: how many records it processed, the failed ones by reason and the
 * ones it did not apply to.
 */
export default class BulkResultModal<M extends Model = Model, Attrs extends BulkResultModalAttrs<M> = BulkResultModalAttrs<M>> extends Modal<Attrs> {
  className(): string {
    return 'BulkResultModal Modal--small';
  }

  title(): Mithril.Children {
    const { action, summary } = this.attrs;

    return forCount(action.result?.title ?? action.label, summary.ok.length);
  }

  content(): Mithril.Children {
    return [
      <div className="Modal-body">{this.bodyItems().toArray()}</div>,
      <div className="Modal-footer">
        <Button className="Button Button--primary BulkResultModal-close" onclick={() => this.hide()}>
          {app.translator.trans('core.admin.resource.bulk.close_button')}
        </Button>
      </div>,
    ];
  }

  label(model: M): string {
    return this.attrs.definition ? this.attrs.definition.recordLabel(model) : recordLabel(model);
  }

  bodyItems(): ItemList<Mithril.Children> {
    const { ok, failed, skipped } = this.attrs.summary;
    const items = new ItemList<Mithril.Children>();
    const result = this.attrs.action.result;

    items.add(
      'done',
      <p className="BulkResultModal-done" data-count={ok.length}>
        {forCount(result?.done, ok.length) ?? app.translator.trans('core.lib.resource.bulk.result_processed', { count: ok.length })}
      </p>,
      100
    );

    if (failed.length) {
      items.add(
        'failed',
        <div className="BulkResultModal-failed" data-count={failed.length}>
          {this.failureGroups().map((group) =>
            this.groupView(
              group.models,
              app.translator.trans('core.lib.resource.bulk.result_failed_group', { count: group.models.length, reason: group.reason }),
              { 'data-key': group.key }
            )
          )}
        </div>,
        90
      );
    }

    if (skipped.length) {
      items.add(
        'skipped',
        <div className="BulkResultModal-skipped" data-count={skipped.length}>
          {this.groupView(
            skipped,
            forCount(result?.skipped, skipped.length) ?? app.translator.trans('core.lib.resource.bulk.result_skipped', { count: skipped.length })
          )}
        </div>,
        80
      );
    }

    return items;
  }

  groupView(models: M[], summary: Mithril.Children, attrs: Record<string, unknown> = {}): Mithril.Children {
    return (
      <details className="BulkResultModal-group" data-count={models.length} {...attrs}>
        <summary>{summary}</summary>
        <ul>
          {models.map((model) => (
            <li data-id={model.id()}>{this.label(model)}</li>
          ))}
        </ul>
      </details>
    );
  }

  failureGroups(): FailureGroup<M>[] {
    const groups = new Map<string, FailureGroup<M>>();

    this.attrs.summary.failed.forEach(({ model, error }) => {
      const first = error instanceof RequestError ? error.response?.errors?.[0] : undefined;
      const key = first?.code || first?.detail || 'unknown';
      const group = groups.get(key);

      if (group) group.models.push(model);
      else groups.set(key, { key, reason: this.reason(error), models: [model] });
    });

    return [...groups.values()];
  }

  reason(error: unknown): Mithril.Children {
    if (error instanceof RequestError) {
      const detail = error.response?.errors?.[0]?.detail;

      if (detail) return detail;
      if (error.alert?.content) return error.alert.content as Mithril.Children;
    }

    return app.translator.trans('core.admin.resource.bulk.result_unknown_error');
  }
}
