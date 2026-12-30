import app from 'flarum/admin/app';
import type { Extension } from 'flarum/admin/AdminApplication';
import { alertError } from './errors';
import { runPanelReady } from './runPanel';

export default async function removeWithExtensionManager(extension: Extension): Promise<void> {
  const page = app.current;

  try {
    await runPanelReady();

    // Left meanwhile: too late to start anything, or to take them anywhere.
    if (app.current !== page) return;

    await app.request({
      method: 'POST',
      url: app.forum.attribute('apiUrl') + '/extension-manager/update',
      body: { packages: [extension.name], mode: 'remove' },
      errorHandler: alertError('flarum-extension-manager.admin.run.start_failed'),
    });
  } catch {
    // Already shown, by runPanelReady() or alertError().
    return;
  }

  m.route.set(app.route('extension', { id: 'flarum-extension-manager' }));
}
