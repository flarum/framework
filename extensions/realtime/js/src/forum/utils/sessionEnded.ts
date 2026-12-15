import app from 'flarum/forum/app';
import Button from 'flarum/common/components/Button';

let alertId: number | null = null;

/**
 * The forum refused this page's own user channel, so its session has ended while
 * the page still shows the user signed in, and no more updates will arrive.
 */
export function userChannelRefused(error?: { status?: number }): void {
  if (error?.status !== 403) return;
  if (alertId !== null && app.alerts.getActiveAlerts()[alertId]) return;

  alertId = app.alerts.show(
    {
      type: 'error',
      controls: [
        m(Button, { className: 'Button Button--link', onclick: logInAgain }, app.translator.trans('flarum-realtime.forum.session-ended.log-in')),
      ],
    },
    app.translator.trans('flarum-realtime.forum.session-ended.message')
  );
}

/**
 * The forum gave the ended session a new CSRF token, which the login form needs
 * and which only a successful request through `app.request` picks up. Fetched on
 * the click: earlier requests from the ended session can each replace it.
 */
export function logInAgain(): Promise<void> {
  return app.request({ method: 'GET', url: app.forum.attribute<string>('apiUrl'), errorHandler: () => {} }).then(
    () => {
      // Not returned: `show()` reports its own failure, and nothing handles the promise `onclick` gets.
      app.modal.show(() => import('flarum/forum/components/LogInModal'));
    },
    () => window.location.reload()
  );
}
