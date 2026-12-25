import app from '../../app';
import type Model from '../../../common/Model';
import type { ExportColumn } from '../../../common/resource/csv';
import type ResourceListState from '../../../common/resource/ResourceListState';

export default class CsvExport<M extends Model = Model> {
  running: { controller: AbortController; rows: number; total: number | null } | null = null;

  constructor(readonly list: ResourceListState<M>) {}

  /** Does nothing while an export runs. Resolves even when the export fails or is cancelled. */
  start(columns: [string, ExportColumn<M>][]): Promise<void> {
    if (this.running) return Promise.resolve();

    const controller = new AbortController();
    this.running = { controller, rows: 0, total: null };
    m.redraw();

    return import('../../../common/resource/csv')
      .then(({ exportCsv }) =>
        exportCsv(this.list, {
          columns,
          signal: controller.signal,
          onProgress: (rows, total) => {
            if (this.running) Object.assign(this.running, { rows, total });
            m.redraw();
          },
        })
      )
      .then(({ rows, truncated }) => {
        if (truncated) app.alerts.show({ type: 'warning' }, app.translator.trans('core.admin.resource.table.export_truncated', { count: rows }));
      })
      .catch((error) => {
        if (error?.name === 'AbortError') return;

        console.error(`CsvExport(${this.list.definition.type}): export failed`, error);
        app.alerts.show({ type: 'error' }, app.translator.trans('core.admin.resource.table.export_error'));
      })
      .finally(() => {
        this.running = null;
        m.redraw();
      });
  }

  cancel(): void {
    this.running?.controller.abort();
  }
}
