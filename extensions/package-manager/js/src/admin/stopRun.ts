import app from 'flarum/admin/app';
import apiUrl from './apiUrl';
import { alertError } from './errors';
import type { StepPayload } from './types';

/** Stop is asked for: what the update already changed stays until Undo. */
export function confirmStop(onconfirm: () => void): void {
  app
    .confirm({
      title: app.translator.trans('flarum-extension-manager.admin.run.stop'),
      message: app.translator.trans('flarum-extension-manager.admin.run.stop_confirm'),
      confirmText: app.translator.trans('flarum-extension-manager.admin.run.stop'),
      danger: true,
    })
    .then((confirmed) => confirmed && onconfirm());
}

/**
 * Ends the run between two steps (Api\Controller\StopController). Refused, with
 * the reason shown, while the new files are going in: that takes seconds.
 */
export function requestStop(): Promise<StepPayload> {
  return app.request<StepPayload>({
    method: 'POST',
    url: apiUrl() + '/extension-manager/stop',
    errorHandler: alertError('flarum-extension-manager.admin.run.stop_failed'),
  });
}
