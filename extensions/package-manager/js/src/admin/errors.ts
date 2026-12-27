import app from 'flarum/admin/app';
import type RequestError from 'flarum/common/utils/RequestError';
import type { AlertIdentifier } from 'flarum/common/states/AlertManagerState';
import type { ErrorPayload } from './types';

/** The body of a refused request, whatever shape the server sent it in. */
export function errorPayload(e: unknown): ErrorPayload {
  const response = (e as RequestError | null)?.response;

  return response && typeof response === 'object' ? (response as ErrorPayload) : {};
}

/**
 * The server's own explanation of a refusal, as plain text, or null if it gave none.
 *
 * The server's words are kept on purpose: every refusal it sends names the
 * situation — a host too small, a run already going, a value that is not a
 * hostname — and "could not save" throws away the only part anybody can act on.
 */
export function serverMessage(e: unknown): string | null {
  const body = errorPayload(e);
  const details = (body.errors || []).map((error) => error.detail).filter((detail): detail is string => !!detail);

  if (details.length) return details.join(' ');

  return body.error || null;
}

/**
 * An `errorHandler` for `app.request` that shows why a request failed through
 * Flarum's alerts: the server's words when it sent any, otherwise the string
 * `fallbackKey` names. It replaces Flarum's generic alert rather than adding a
 * second one beside it. Without a `fallbackKey`, Flarum's is the fallback.
 */
export function alertError(fallbackKey?: string) {
  return (e: RequestError): void | false => {
    const message = serverMessage(e) || (fallbackKey && app.translator.trans(fallbackKey, {}, true));

    // Core shows its own alert when the handler returns false.
    if (!message) return false;

    app.alerts.show({ type: 'error' }, message);
  };
}

/** What only the admin can put right, so the server's words are shown even while polling. */
const NEEDS_ADMIN = ['extension_manager_stuck', 'file_unwritable', 'file_unreadable', 'lock_failed'];

/**
 * An `errorHandler` for a request that repeats on a timer, such as the run
 * panel's polling: core's alert for the first failure, and nothing more until
 * `clear()` says the requests are getting through again.
 *
 * Core's own handler fires on every failed request, so an expired session or a
 * proxy answering 502 added one alert per poll, and in debug mode opened its
 * error modal over the page each time. Core's alert is reused as it is, so the
 * message and, in debug mode, the button that opens the details stay core's.
 * Dismissing it does not bring it back during the same run of failures.
 */
export function alertOnce() {
  let key: AlertIdentifier | null = null;
  let explained = false;

  return {
    handler: (e: RequestError): void => {
      const needsAdmin = !!errorPayload(e).errors?.some((error) => NEEDS_ADMIN.includes(error.code ?? ''));

      if (key !== null && (explained || !needsAdmin)) return;

      // Nothing the page does helps here: only the server's own words say what to do.
      if (needsAdmin) {
        if (key !== null) app.alerts.dismiss(key);

        explained = true;
        key = app.alerts.show({ type: 'error' }, serverMessage(e) || '');

        return;
      }

      key = e.alert
        ? app.alerts.show(e.alert, e.alert.content)
        : app.alerts.show({ type: 'error' }, app.translator.trans('flarum-extension-manager.admin.run.cannot_reach_short', {}, true));
    },
    clear: (): void => {
      if (key === null) return;

      app.alerts.dismiss(key);
      key = null;
      explained = false;
    },
  };
}
