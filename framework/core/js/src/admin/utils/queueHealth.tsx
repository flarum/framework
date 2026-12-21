import app from '../app';
import ItemList from '../../common/utils/ItemList';
import Link from '../../common/components/Link';
import type { AlertAttrs } from '../../common/components/Alert';
import type Mithril from 'mithril';

export interface QueueHealthAlert {
  alert: AlertAttrs;
  content: Mithril.Children;
}

const QUEUE_DOCS_URL = 'https://docs.flarum.org/queue';
const SCHEDULER_DOCS_URL = 'https://docs.flarum.org/scheduler';

/**
 * @param includeSyncInDebug Debug mode usually means a local install, where `sync` is fine.
 */
export function queueHealthAlerts(includeSyncInDebug = false): ItemList<QueueHealthAlert> {
  const items = new ItemList<QueueHealthAlert>();
  const driver = app.data.queueDriver || 'sync';

  if (driver === 'sync' && (includeSyncInDebug || !app.data.debugEnabled)) {
    items.add('sync', {
      alert: {
        type: 'warning',
        dismissible: false,
        title: app.translator.trans('core.admin.queue_health.sync.label'),
        icon: 'fas fa-hourglass-half',
      },
      content: app.translator.trans(`core.admin.queue_health.sync.${app.data.schedulerState === 'active' ? 'detail' : 'detail_no_scheduler'}`, {
        link: <Link href={QUEUE_DOCS_URL} external={true} target="_blank" />,
      }),
    });
  }

  const backlog = app.data.queueBacklog;

  // Pausing from the Advanced page updates pausedQueues without a reload.
  const paused = app.data.pausedQueues ?? [];

  if (driver !== 'database' || !backlog || paused.includes('*') || paused.includes(backlog.queue)) {
    return items;
  }

  const params = { queue: backlog.queue, minutes: Math.floor(backlog.age / 60) };

  // A late job is the evidence; whether a worker is running tells a stopped
  // queue from a busy one, however the forum runs its workers.
  if (!app.data.queueWorkerActive) {
    items.add('notProcessing', {
      alert: {
        type: 'error',
        dismissible: false,
        title: app.translator.trans('core.admin.queue_health.not_processing.label'),
        icon: 'fas fa-exclamation-triangle',
      },
      content: app.translator.trans(
        `core.admin.queue_health.not_processing.${app.data.schedulerState === 'never-run' ? 'detail_never_run' : 'detail'}`,
        { ...params, link: <Link href={SCHEDULER_DOCS_URL} external={true} target="_blank" /> }
      ),
    });
  } else {
    items.add('backlog', {
      alert: {
        type: 'warning',
        dismissible: false,
        title: app.translator.trans('core.admin.queue_health.backlog.label'),
        icon: 'fas fa-stream',
      },
      content: app.translator.trans('core.admin.queue_health.backlog.detail', {
        ...params,
        link: <Link href={QUEUE_DOCS_URL} external={true} target="_blank" />,
      }),
    });
  }

  return items;
}
