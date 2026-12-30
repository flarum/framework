import app from 'flarum/admin/app';
import LazyComponent from './components/LazyComponent';

export const loadRunPanel = () => import('./components/RunPanel');

/** Core holds an import() that failed offline until the browser is back online, long after the click it was for. */
function connectionLost(): Promise<never> {
  return new Promise((_, reject) => {
    const lost = () => reject(new Error('The browser is offline.'));

    if (navigator.onLine) window.addEventListener('offline', lost, { once: true });
    else lost();
  });
}

/**
 * Waited for before a run is started, never after: the browser may be all that
 * moves a run along, and it does that from the panel.
 */
export async function runPanelReady(): Promise<void> {
  if (LazyComponent.isLoaded(loadRunPanel)) return;

  try {
    await Promise.race([LazyComponent.fetch(loadRunPanel), connectionLost()]);
  } catch (error) {
    console.error(error);

    // Core has an alert of its own up while the browser is offline.
    if (navigator.onLine) app.alerts.show({ type: 'error' }, app.translator.trans('core.lib.error.generic_message'));

    throw error;
  }
}
