import app from 'flarum/admin/app';
import apiUrl from './apiUrl';
import { alertError } from './errors';
import type { StepPayload } from './types';

export function confirmStop(onconfirm: () => void): void {
  app
    .confirm({
      title: app.translator.trans('flarum-extension-manager.admin.run.stop_confirm_title'),
      message: app.translator.trans('flarum-extension-manager.admin.run.stop_confirm'),
      confirmText: app.translator.trans('flarum-extension-manager.admin.run.stop_confirm_button'),
      danger: true,
    })
    .then((confirmed) => confirmed && onconfirm());
}

/** Names the run the admin confirmed, so a newer run is never stopped by mistake. */
export function requestStop(runId: string): Promise<StepPayload> {
  return app.request<StepPayload>({
    method: 'POST',
    url: apiUrl() + '/extension-manager/stop',
    body: { run: runId },
    errorHandler: alertError('flarum-extension-manager.admin.run.stop_failed'),
  });
}
