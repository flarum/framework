import app from 'flarum/admin/app';
import { alertError } from './errors';
import type { RollbackPayload, Run } from './types';

/**
 * Asks before undoing a run, and says whether the database goes back too.
 * Every undo an admin starts comes through here.
 */
export function confirmRollback(run: Run, onconfirm: () => void): void {
  const count = run.migrations?.length || 0;

  app
    .confirm({
      title: app.translator.trans('flarum-extension-manager.admin.run.roll_back_confirm_title'),
      message: count
        ? app.translator.trans('flarum-extension-manager.admin.run.roll_back_confirm_db', { count })
        : app.translator.trans('flarum-extension-manager.admin.run.roll_back_confirm'),
      confirmText: app.translator.trans('flarum-extension-manager.admin.run.roll_back_confirm_button'),
      danger: true,
    })
    .then((confirmed) => confirmed && onconfirm());
}

/** Names the run the admin confirmed: the endpoint only acts on the latest. A refusal is shown as the server's words. */
export function requestRollback(runId: string): Promise<RollbackPayload> {
  return app.request<RollbackPayload>({
    method: 'POST',
    url: app.forum.attribute('apiUrl') + '/extension-manager/rollback',
    body: { run: runId },
    errorHandler: alertError('flarum-extension-manager.admin.run.rollback_failed'),
  });
}
