import app from '../../forum/app';
import UserPage, { IUserPageAttrs } from './UserPage';
import ItemList from '../../common/utils/ItemList';
import FieldSet from '../../common/components/FieldSet';
import listItems from '../../common/helpers/listItems';
import extractText from '../../common/utils/extractText';
import AccessTokensList from './AccessTokensList';
import Placeholder from '../../common/components/Placeholder';
import LoadingIndicator from '../../common/components/LoadingIndicator';
import Button from '../../common/components/Button';
import NewAccessTokenModal from './NewAccessTokenModal';
import type AccessToken from '../../common/models/AccessToken';
import type Mithril from 'mithril';
import Tooltip from '../../common/components/Tooltip';
import UserSecurityPageState from '../states/UserSecurityPageState';

/**
 * The `UserSecurityPage` component displays the user's security control panel, in
 * the context of their user profile.
 */
export default class UserSecurityPage<CustomAttrs extends IUserPageAttrs = IUserPageAttrs> extends UserPage<CustomAttrs, UserSecurityPageState> {
  state = new UserSecurityPageState();

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    const routeUsername = m.route.param('username');

    if (routeUsername !== app.session.user?.slug() && !app.forum.attribute<boolean>('canModerateAccessTokens')) {
      this.leave();
    }

    app.setTitle(extractText(app.translator.trans('core.forum.security.title')));

    const page = app.current;

    this.loadUser(routeUsername).then(
      () => {
        // A failure would show its alert on the page the visitor went to.
        if (app.current !== page) return;

        if (this.user !== app.session.user && !this.user!.canModerateAccessTokens()) {
          this.leave();
          return;
        }

        this.loadTokens();
      },
      () => {} // `loadUser` has the page show the error.
    );
  }

  /**
   * Send a visitor who may not see this page to the forum's home, keeping it
   * out of the history so that going back doesn't return to it.
   */
  protected leave(): void {
    m.route.set((app.forum.attribute<string>('basePath') || '') + '/', null, { replace: true });
  }

  content() {
    return (
      <div className="UserSecurityPage">
        <ul>{listItems(this.settingsItems().toArray())}</ul>
      </div>
    );
  }

  /**
   * Build an item list for the user's settings controls. Developer tokens
   * (30), sessions (20) and logging out everywhere (10) come in that order,
   * so an extension can place a section between them.
   */
  settingsItems() {
    const items = new ItemList<Mithril.Children>();

    if (
      app.forum.attribute('canCreateAccessToken') ||
      app.forum.attribute('canModerateAccessTokens') ||
      (this.state.hasLoadedTokens() && this.state.getDeveloperTokens()?.length)
    ) {
      items.add(
        'developerTokens',
        <FieldSet className="UserSecurityPage-developerTokens" label={app.translator.trans(`core.forum.security.developer_tokens_heading`)}>
          {this.developerTokensItems().toArray()}
        </FieldSet>,
        30
      );
    } else if (!this.state.hasLoadedTokens() && !this.state.failedToLoadTokens) {
      items.add('developerTokens', <LoadingIndicator />, 30);
    }

    items.add(
      'sessions',
      <FieldSet className="UserSecurityPage-sessions" label={app.translator.trans(`core.forum.security.sessions_heading`)}>
        {this.sessionsItems().toArray()}
      </FieldSet>,
      20
    );

    if (this.user!.id() === app.session.user!.id()) {
      items.add(
        'globalLogout',
        <FieldSet
          className="FieldSet--col UserSecurityPage-globalLogout"
          label={app.translator.trans('core.forum.security.global_logout.heading')}
          description={app.translator.trans('core.forum.security.global_logout.help_text')}
        >
          <Button
            className="Button"
            icon="fas fa-sign-out-alt"
            onclick={this.globalLogout.bind(this)}
            loading={this.state.loadingGlobalLogout}
            disabled={this.state.loadingTerminateSessions}
          >
            {app.translator.trans('core.forum.security.global_logout.log_out_button')}
          </Button>
        </FieldSet>,
        10
      );
    }

    return items;
  }

  /**
   * Build an item list for the user's access accessToken settings.
   */
  developerTokensItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'accessTokenList',
      this.state.failedToLoadTokens ? (
        <Placeholder text={app.translator.trans('core.lib.error.generic_message')} />
      ) : !this.state.hasLoadedTokens() ? (
        <LoadingIndicator />
      ) : (
        <AccessTokensList
          type="developer_token"
          ondelete={(token: AccessToken) => {
            this.state.removeToken(token);
            m.redraw();
          }}
          tokens={this.state.getDeveloperTokens()}
          icon="fas fa-key"
          hideTokens={false}
        />
      )
    );

    if (this.user!.id() === app.session.user!.id()) {
      items.add(
        'newAccessToken',
        <div className="UserSecurityPage-controls">
          <Button
            className="Button"
            disabled={!app.forum.attribute<boolean>('canCreateAccessToken') || this.state.failedToLoadTokens}
            onclick={() =>
              app.modal.show(NewAccessTokenModal, {
                onsuccess: (token: AccessToken) => {
                  this.state.pushToken(token);
                  m.redraw();
                },
              })
            }
          >
            {app.translator.trans('core.forum.security.new_access_token_button')}
          </Button>
        </div>
      );
    }

    return items;
  }

  /**
   * Build an item list for the user's access accessToken settings.
   */
  sessionsItems() {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'sessionsList',
      this.state.failedToLoadTokens ? (
        <Placeholder text={app.translator.trans('core.lib.error.generic_message')} />
      ) : !this.state.hasLoadedTokens() ? (
        <LoadingIndicator />
      ) : (
        <AccessTokensList
          type="session"
          ondelete={(token: AccessToken) => {
            this.state.removeToken(token);
            m.redraw();
          }}
          tokens={this.state.getSessionTokens()}
          icon="fas fa-laptop"
          hideTokens={true}
        />
      )
    );

    if (this.user!.id() === app.session.user!.id()) {
      const isDisabled = !this.state.hasOtherActiveSessions();

      let terminateAllOthersButton = (
        <Button
          className="Button"
          onclick={this.terminateAllOtherSessions.bind(this)}
          loading={this.state.loadingTerminateSessions}
          disabled={this.state.loadingGlobalLogout || isDisabled}
        >
          {app.translator.trans('core.forum.security.terminate_all_other_sessions')}
        </Button>
      );

      if (isDisabled && !this.state.failedToLoadTokens) {
        terminateAllOthersButton = (
          <Tooltip text={app.translator.trans('core.forum.security.cannot_terminate_current_session')}>
            <span tabindex="0">{terminateAllOthersButton}</span>
          </Tooltip>
        );
      }

      items.add('terminateAllOtherSessions', <div className="UserSecurityPage-controls">{terminateAllOthersButton}</div>);
    }

    return items;
  }

  loadTokens() {
    const userId = this.user!.id();

    // Load session tokens
    const sessionsPromise = app.store
      .find<AccessToken[]>('access-tokens', {
        filter: {
          user: userId,
          '-type': 'developer',
        },
      })
      .then((tokens) => {
        return tokens;
      });

    // Load developer tokens
    const developerPromise = app.store
      .find<AccessToken[]>('access-tokens', {
        filter: {
          user: userId,
          type: 'developer',
        },
      })
      .then((tokens) => {
        return tokens;
      });

    return Promise.all([sessionsPromise, developerPromise]).then(
      ([sessions, developerTokens]) => {
        const allTokens = [...sessions, ...developerTokens];
        this.state.setTokens(allTokens);
        m.redraw();
      },
      () => {
        this.state.failedToLoadTokens = true;
        m.redraw();
      }
    );
  }

  async terminateAllOtherSessions() {
    const confirmed = await app.confirm({
      title: app.translator.trans('core.forum.security.terminate_all_other_sessions_confirmation_title'),
      message: app.translator.trans('core.forum.security.terminate_all_other_sessions_confirmation'),
      confirmText: app.translator.trans('core.forum.security.terminate_all_other_sessions'),
      danger: true,
    });

    if (!confirmed) return;

    this.state.loadingTerminateSessions = true;

    return app
      .request({
        method: 'DELETE',
        url: app.forum.attribute('apiUrl') + '/sessions',
      })
      .then(() => {
        // Count terminated sessions first.
        const count = this.state.getOtherSessionTokens().length;

        this.state.removeOtherSessionTokens();

        app.alerts.show({ type: 'success' }, app.translator.trans('core.forum.security.session_terminated', { count }));
      })
      .catch(() => {
        app.alerts.show({ type: 'error' }, app.translator.trans('core.forum.security.session_termination_failed'));
      })
      .finally(() => {
        this.state.loadingTerminateSessions = false;
        m.redraw();
      });
  }

  globalLogout() {
    this.state.loadingGlobalLogout = true;

    return app
      .request({
        method: 'POST',
        url: app.forum.attribute<string>('baseUrl') + '/global-logout',
      })
      .then(() => window.location.reload())
      .finally(() => {
        this.state.loadingGlobalLogout = false;
        m.redraw();
      });
  }
}
