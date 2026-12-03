import app from 'flarum/forum/app';
import DefaultResolver from 'flarum/common/resolvers/DefaultResolver';
import openComposeLink, { parseComposeLink, queryOf, queueComposeLink } from '../utils/openComposeLink';

/** The link's address is replaced, so going back or reloading doesn't open it again. */
export default class ComposeLinkResolver extends DefaultResolver<any, any, Record<string, unknown>> {
  async onmatch(args: Record<string, unknown>, requestedPath: string, route: string) {
    const actor = app.session.user;

    // A guest stays on the link: the page asks them to log in, and the reload after it opens the link.
    if (!actor) {
      return super.onmatch(args, requestedPath, route);
    }

    // Setting the route while this one is matching drops this match.
    const leave = () => m.route.set(app.route('messages'), null, { replace: true });

    // Followed from a page of the forum, back to it as the member left it:
    // its history entry can be older than where they had scrolled to. On a
    // page load, no page is shown yet, and going back would leave the forum.
    const stay = () => (app.current.type ? window.history.back() : leave());

    if (!actor.canSendAnyMessage()) {
      app.alerts.show({ type: 'error' }, app.translator.trans('flarum-messages.forum.compose_link.cannot_send_message_text'));
      stay();

      return super.onmatch(args, requestedPath, route);
    }

    const link = parseComposeLink(queryOf(requestedPath));
    const href = window.location.href;

    // Asked while the page they came from is still shown: the messages page
    // closes any open modal when it starts.
    const discard = await app.composer.confirmExit();

    // The member went back, or elsewhere, while asked.
    if (window.location.href !== href) {
      return super.onmatch(args, requestedPath, route);
    }

    if (!discard) {
      stay();
      app.composer.show();

      return super.onmatch(args, requestedPath, route);
    }

    app.composer.hide();

    // An unchanged route doesn't start the messages page again, so it wouldn't take a queued link.
    if (app.current.get('routeName') === 'messages') {
      openComposeLink(link);
    } else {
      queueComposeLink(link);
    }

    leave();

    return super.onmatch(args, requestedPath, route);
  }
}
